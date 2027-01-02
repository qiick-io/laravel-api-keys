<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Laravel;

use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Support\Env;
use Illuminate\Support\ServiceProvider;
use Qiick\ApiKeys\ApiKeyAuthenticationService;
use Qiick\ApiKeys\AppEnvironmentService;
use Qiick\ApiKeys\AuthenticationResultData;
use Qiick\ApiKeys\CacheAttemptLimiterService;
use Qiick\ApiKeys\CacheLegacyFormatWarningGateService;
use Qiick\ApiKeys\ConfigLifetimePolicy;
use Qiick\ApiKeys\Console\Commands\CheckApiKeysCommand;
use Qiick\ApiKeys\Console\Commands\NotifyExpiringApiKeysCommand;
use Qiick\ApiKeys\Console\Commands\PruneExpiredQuotasCommand;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use Qiick\ApiKeys\Contracts\ClockContract;
use Qiick\ApiKeys\Contracts\EnvironmentResolverContract;
use Qiick\ApiKeys\Contracts\LegacyFormatWarningGateContract;
use Qiick\ApiKeys\Contracts\LegacyTokenMatcherContract;
use Qiick\ApiKeys\Contracts\LifetimePolicyContract;
use Qiick\ApiKeys\Contracts\RandomSourceContract;
use Qiick\ApiKeys\Enums\ExpiryRecipientEnum;
use Qiick\ApiKeys\Enums\TokenEnvironmentEnum;
use Qiick\ApiKeys\Exceptions\ApiKeyRejectionException;
use Qiick\ApiKeys\FailedAttemptLimiterService;
use Qiick\ApiKeys\GeneratedTokenData;
use Qiick\ApiKeys\LegacyCutoffService;
use Qiick\ApiKeys\NoticeDeliveryStatusService;
use Qiick\ApiKeys\Notifications\ApiKeyExpiringNotification;
use Qiick\ApiKeys\Notifications\ApiKeyLegacyFormatWarningNotification;
use Qiick\ApiKeys\ParsedTokenData;
use Qiick\ApiKeys\RandomBytesService;
use Qiick\ApiKeys\RotationData;
use Qiick\ApiKeys\RotationService;
use Qiick\ApiKeys\SystemClockService;
use Qiick\ApiKeys\Testing\FakeApiKeyRepository;
use Qiick\ApiKeys\Testing\InMemoryApiKeyRecord;
use Qiick\ApiKeys\TokenCodecService;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\VarDumper\Cloner\AbstractCloner;
use Symfony\Component\VarDumper\VarDumper;

/**
 * @api Registers the package in a Laravel app. Auto-discovered through
 * `extra.laravel.providers` in composer.json.
 *
 * Products bind ApiKeyRepositoryContract, KeyAuthorizerContract, ScopeVocabularyContract and
 * ExpiryRecipientResolverContract themselves. No HTTP middleware ships; the expiry
 * command is registered here.
 */
final class ApiKeysServiceProvider extends ServiceProvider
{
    private const int MAX_DEFAULT_RATE_LIMIT_PER_MINUTE = 6_000;

    /** Caps every setting counted in days, so date arithmetic stays inside four-digit years. */
    private const int MAX_LIFETIME_DAYS = 36_500;

    // Pest cannot instrument constant declarations. StrictConfigTest pins both maximums below.
    /** One year. */
    private const int MAX_ROTATION_GRACE_HOURS = 8_760; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    /** One day: `api-keys:notify-expiring` runs daily, so a longer lease would outlive the next run. */
    private const int MAX_CLAIM_LEASE_SECONDS = 86_400; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    /**
     * @internal Defaults of the keys nested one level down, by path under `api-keys.`.
     *
     * mergeConfigFrom() merges only the top level, so a config a product published
     * before one of these keys existed would read it as null. Constants, not the
     * config file evaluated again: under `config:cache` the environment is not
     * loaded. PublishedConfigDefaultsTest keeps them equal to the file's values
     * with no env vars set.
     *
     * @return array<string, mixed>
     */
    public static function nestedDefaults(): array
    {
        return [
            'expiry.notice_days' => 7,
            'expiry.claim_lease_seconds' => 900,
            'expiry.recipients' => ['owner', 'issuer'],
            'expiry.notification' => ApiKeyExpiringNotification::class,
            'quotas.schedule' => true,
            'legacy.accept_until' => null,
            'legacy.warn_days_before' => 90,
            'legacy.warning_notification' => ApiKeyLegacyFormatWarningNotification::class,
        ];
    }

    public function register(): void
    {
        $this->registerDiagnosticCasters();
        $this->mergeConfigFrom(__DIR__.'/../../config/api-keys.php', 'api-keys');
        $this->fillMissingNestedDefaults();

        $this->registerDefaultSeams();
        $this->registerAttemptLimiters();
        $this->registerEnvironmentResolver();
        $this->registerTokenCodec();
        $this->registerRotation();
        $this->registerAuthenticator();
        $this->registerRejectionSettings();
        $this->app->scoped(NoticeDeliveryStatusService::class);
    }

    /**
     * Replace the raw property dump with the same safe projection as native debug output.
     * The casters capture no application or request state.
     */
    private function registerDiagnosticCasters(): void
    {
        if (! class_exists(AbstractCloner::class)) {
            return;
        }

        $casters = array_fill_keys([
            AuthenticationResultData::class,
            GeneratedTokenData::class,
            ParsedTokenData::class,
            RotationData::class,
            FakeApiKeyRepository::class,
            InMemoryApiKeyRecord::class,
        ], static fn (AuthenticationResultData|GeneratedTokenData|ParsedTokenData|RotationData|FakeApiKeyRepository|InMemoryApiKeyRecord $holder): array => $holder->__debugInfo());
        AbstractCloner::$defaultCasters = array_replace(AbstractCloner::$defaultCasters, $casters);

        // Laravel's foundation provider already built a cloner from the old defaults.
        // Add the casters to that cloner while preserving the configured dump handler.
        $handler = VarDumper::setHandler(null);
        VarDumper::setHandler($handler);
        $cloner = $handler instanceof \Closure
            ? (new \ReflectionFunction($handler))->getClosureUsedVariables()['cloner'] ?? null
            : null;

        if ($cloner instanceof AbstractCloner) {
            $cloner->addCasters($casters);
        }
    }

    /**
     * Scoped, so an override set during one request or job is gone in the
     * next (F4): the URL falls back to config, the translator to none.
     */
    private function registerRejectionSettings(): void
    {
        $this->app->scoped(
            ApiKeyRejectionException::RESOURCE_METADATA_URL_BINDING,
            fn (): ?string => ApiKeyRejectionException::checkedResourceMetadataUrl($this->resourceMetadataUrl()),
        );
        $this->app->scoped(ApiKeyRejectionException::TRANSLATOR_BINDING, static fn (): ?callable => null);
    }

    /**
     * The clock, the random source and the legacy-warning gate products may replace in tests.
     */
    private function registerDefaultSeams(): void
    {
        $this->app->singleton(ClockContract::class, SystemClockService::class);
        $this->app->singleton(RandomSourceContract::class, RandomBytesService::class);
        $this->app->singleton(LegacyFormatWarningGateContract::class, CacheLegacyFormatWarningGateService::class);
    }

    /**
     * The per-key rate-limit counter and the failed-attempt limiter on top of it.
     */
    private function registerAttemptLimiters(): void
    {
        // Laravel's RateLimiter on api-keys.cache_store (null: the default store); a product binding wins.
        $this->app->singletonIf(
            AttemptLimiterContract::class,
            fn (Application $app): AttemptLimiterContract => new CacheAttemptLimiterService($this->attemptCacheStore()),
        );

        // The failed-attempt limiter products pass to ApiKeyAuthenticationService, sized by api-keys.failed_attempts_per_minute.
        $this->app->singletonIf(
            FailedAttemptLimiterService::class,
            fn (Application $app): FailedAttemptLimiterService => new FailedAttemptLimiterService(
                $app->make(AttemptLimiterContract::class),
                $this->failedAttemptsPerMinute(),
            ),
        );
    }

    /**
     * Live or test tokens: `api-keys.environment` when set, else the app environment.
     */
    private function registerEnvironmentResolver(): void
    {
        $this->app->singleton(EnvironmentResolverContract::class, function (Application $app): EnvironmentResolverContract {
            $configured = $this->config($app)->get('api-keys.environment');

            if (is_string($configured) && $configured !== '') {
                $environment = TokenEnvironmentEnum::tryFrom($configured);

                if ($environment === null) {
                    throw new \InvalidArgumentException(
                        'api-keys.environment must be "live" or "test" when set.'
                    );
                }

                return new AppEnvironmentService($environment === TokenEnvironmentEnum::Live);
            }

            return new AppEnvironmentService($app->environment('production'));
        });
    }

    /**
     * The codec, validated at resolve time: product prefix, token version and legacy matchers.
     */
    private function registerTokenCodec(): void
    {
        $this->app->singleton(TokenCodecService::class, function (Application $app): TokenCodecService {
            $productPrefix = $this->config($app)->get('api-keys.product_prefix');

            if (! is_string($productPrefix) || $productPrefix === '') {
                throw new \InvalidArgumentException(
                    'api-keys.product_prefix must be set to a three-letter product code before issuing tokens.'
                );
            }

            $legacyMatchers = $this->configuredLegacyMatchers();
            $legacyAcceptUntil = $this->validatedLegacyAcceptUntil();
            $tokenVersion = $this->config($app)->get('api-keys.token_version', TokenCodecService::DEFAULT_TOKEN_VERSION);

            if (! in_array($tokenVersion, TokenCodecService::ISSUABLE_TOKEN_VERSIONS, true)) {
                throw new \InvalidArgumentException(
                    'api-keys.token_version must be 1 or 2.'
                );
            }

            return new TokenCodecService(
                productPrefix: $productPrefix,
                environment: $app->make(EnvironmentResolverContract::class),
                random: $app->make(RandomSourceContract::class),
                legacyMatchers: $this->resolveLegacyMatchers($app, $legacyMatchers),
                legacyAcceptUntil: $legacyAcceptUntil,
                defaultTokenVersion: $tokenVersion,
                hashAlgorithm: $this->validatedHashAlgorithm(),
            );
        });
    }

    /**
     * Rotation with its grace ceiling, and the lifetime policy it enforces.
     */
    private function registerRotation(): void
    {
        $this->app->singleton(RotationService::class, function (Application $app): RotationService {
            $max = $this->config($app)->get(
                'api-keys.rotation_max_grace_hours',
                RotationService::DEFAULT_MAX_GRACE_HOURS,
            );

            return new RotationService(
                is_int($max) ? $max : RotationService::DEFAULT_MAX_GRACE_HOURS,
                $app->make(LifetimePolicyContract::class),
            );
        });

        // A product's own policy (bound before this provider, or after it) wins.
        $this->app->singletonIf(
            LifetimePolicyContract::class,
            fn (): LifetimePolicyContract => new ConfigLifetimePolicy($this->validatedMaxLifetimeDays()),
        );
    }

    /**
     * The authenticator's usage and rate-limit settings from config. Only the
     * scalars are given: the container still autowires the rest, so a
     * product's own binding, its contextual bindings (`when()->needs()`) and
     * `makeWith()` overrides all keep working, and an unbound
     * UsageSideEffectContract falls back to none.
     */
    private function registerAuthenticator(): void
    {
        $settings = [
            '$usageThrottleSeconds' => fn (): int => $this->wholeNumberSetting('api-keys.usage_throttle_seconds', 0),
            '$bypassThrottleOnIpChange' => fn (): bool => $this->booleanSetting('api-keys.usage_bypass_throttle_on_ip_change'),
            '$defaultRateLimitPerMinute' => fn (): int => $this->defaultRateLimitPerMinute(),
        ];

        // A product that gave one of these before this provider registered keeps its value.
        // Laravel offers no getter for contextual bindings; the property is the container's own.
        $contextual = (new \ReflectionProperty(Container::class, 'contextual'))->getValue($this->app);
        $givenByTheProduct = is_array($contextual) && is_array($contextual[ApiKeyAuthenticationService::class] ?? null)
            ? $contextual[ApiKeyAuthenticationService::class]
            : [];

        foreach ($settings as $parameter => $setting) {
            if (! array_key_exists($parameter, $givenByTheProduct)) {
                $this->app->when(ApiKeyAuthenticationService::class)->needs($parameter)->give($setting);
            }
        }
    }

    public function boot(): void
    {
        if (! $this->isReplacingCachedConfiguration()) {
            $this->validateConfiguration();
        }

        $this->loadViewsFrom(__DIR__.'/../../resources/views', 'api-keys');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../../config/api-keys.php' => config_path('api-keys.php'),
            ], 'api-keys-config');

            $this->commands([
                NotifyExpiringApiKeysCommand::class,
                CheckApiKeysCommand::class,
                PruneExpiredQuotasCommand::class,
            ]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if ($this->booleanSetting('api-keys.quotas.schedule')) {
                $schedule->command('api-keys:prune-quotas')->hourly()->onOneServer()->withoutOverlapping();
            }
        });
    }

    /**
     * An upgrade can refuse values that are already in the config cache. The commands that
     * remove or rebuild that cache must still boot, or the operator has to delete the file by hand.
     * `config:cache` reads the new values in a fresh, uncached application, which validates them.
     */
    private function isReplacingCachedConfiguration(): bool
    {
        return $this->app->runningInConsole()
            && $this->app instanceof CachesConfiguration
            && $this->app->configurationIsCached()
            && in_array((new ArgvInput)->getFirstArgument(), ['config:clear', 'config:cache', 'optimize:clear', 'optimize'], true);
    }

    /**
     * @internal Public only for the package's own commands.
     *
     * Fails fast on settings that would otherwise be read wrong at runtime.
     * Runs at boot, except in {@see isReplacingCachedConfiguration()}, and from `api-keys:check`. The cache store behind the
     * attempt limiter is deliberately not resolved here: a store that cannot
     * connect must not break every artisan command (package:discover,
     * migrations, product tests); `api-keys:check` resolves it and judges it
     * for deploy pipelines.
     *
     * @throws \InvalidArgumentException|\RuntimeException
     */
    public function validateConfiguration(): void
    {
        $this->validatedLegacyAcceptUntil();
        $this->configuredExpiryRecipients();
        $this->validatedHashAlgorithm();
        $this->validatedMaxLifetimeDays();
        $this->config($this->app)->set('api-keys.failed_attempts_per_minute', $this->failedAttemptsPerMinute());
        $this->assertWholeNumberInRange('api-keys.expiry.claim_lease_seconds', 'API_KEYS_EXPIRY_CLAIM_LEASE_SECONDS', 1, self::MAX_CLAIM_LEASE_SECONDS);
        $this->assertWholeNumberInRange('api-keys.legacy.warn_days_before', 'API_KEYS_LEGACY_WARN_DAYS_BEFORE', 0, self::MAX_LIFETIME_DAYS);
        $this->storeWholeNumber('api-keys.token_version', 'API_KEYS_TOKEN_VERSION', 1);
        $this->assertIssuableTokenVersion();
        $this->storeWholeNumber('api-keys.rotation_grace_hours', 'API_KEYS_ROTATION_GRACE_HOURS', 0, self::MAX_ROTATION_GRACE_HOURS);
        $this->storeWholeNumber('api-keys.rotation_max_grace_hours', 'API_KEYS_ROTATION_MAX_GRACE_HOURS', 0, self::MAX_ROTATION_GRACE_HOURS);
        $this->assertGraceWithinCeiling();
        $this->storeWholeNumber('api-keys.usage_throttle_seconds', 'API_KEYS_USAGE_THROTTLE_SECONDS', 0);
        $this->config($this->app)->set('api-keys.default_rate_limit_per_minute', $this->defaultRateLimitPerMinute());
        $this->storeWholeNumber('api-keys.expiry.notice_days', 'API_KEYS_EXPIRY_NOTICE_DAYS', 0, self::MAX_LIFETIME_DAYS);
        $this->storeBoolean('api-keys.usage_bypass_throttle_on_ip_change', 'API_KEYS_USAGE_BYPASS_ON_IP_CHANGE');
        $this->attemptCacheStoreName();
        $this->booleanSetting('api-keys.quotas.schedule');
        // Boot fails on a URL the refusals could not put in a header.
        ApiKeyRejectionException::checkedResourceMetadataUrl($this->resourceMetadataUrl());
    }

    /**
     * @throws \InvalidArgumentException when api-keys.resource_metadata_url is set but not a string
     */
    private function resourceMetadataUrl(): ?string
    {
        $url = $this->config($this->app)->get('api-keys.resource_metadata_url');

        return $url === null || is_string($url)
            ? $url
            : throw new \InvalidArgumentException('The resource metadata URL must be an absolute https URL.');
    }

    private function failedAttemptsPerMinute(): int
    {
        return $this->minuteLimitSetting('api-keys.failed_attempts_per_minute', 'API_KEYS_FAILED_ATTEMPTS_PER_MINUTE', FailedAttemptLimiterService::MAX_ATTEMPTS_PER_MINUTE);
    }

    private function defaultRateLimitPerMinute(): int
    {
        return $this->minuteLimitSetting('api-keys.default_rate_limit_per_minute', 'API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE', self::MAX_DEFAULT_RATE_LIMIT_PER_MINUTE);
    }

    /** Deployment settings can tune a quota, and published config must preserve invalid input for validation. */
    private function minuteLimitSetting(string $key, string $environmentVariable, int $maximum): int
    {
        $configured = $this->wholeNumber($this->config($this->app)->get($key));
        $raw = Env::getRepository()->get($environmentVariable);
        $environmentLimit = $raw === null ? $configured : $this->wholeNumber($raw);

        if ($configured === null || $environmentLimit === null || min($configured, $environmentLimit) < 1 || max($configured, $environmentLimit) > $maximum) {
            throw new \InvalidArgumentException("{$key} ({$environmentVariable}) must be a whole number between 1 and {$maximum}.");
        }

        return $configured;
    }

    /**
     * The cache store the attempt limiter counts on.
     *
     * @throws \InvalidArgumentException when api-keys.cache_store is set but not a store name
     */
    private function attemptCacheStore(): CacheRepository
    {
        /** @var CacheManager $cache */
        $cache = $this->app->make('cache');

        return $cache->store($this->attemptCacheStoreName());
    }

    /**
     * @throws \InvalidArgumentException when api-keys.cache_store is set but not a store name
     */
    private function attemptCacheStoreName(): ?string
    {
        $store = $this->config($this->app)->get('api-keys.cache_store');

        return $store === null || (is_string($store) && $store !== '')
            ? $store
            : throw new \InvalidArgumentException('api-keys.cache_store must be a cache store name, or null for the default store.');
    }

    /**
     * @internal Public only for the package's own commands.
     *
     * A whole-number setting that boot already validated against the same minimum.
     *
     * @throws \InvalidArgumentException when it was changed to something else after boot
     */
    public function wholeNumberSetting(string $key, int $minimum): int
    {
        $value = $this->wholeNumber($this->config($this->app)->get($key));

        if ($value === null || $value < $minimum) {
            throw new \InvalidArgumentException("{$key} must be a whole number >= {$minimum}.");
        }

        return $value;
    }

    /**
     * Fill keys missing from older published config with the shipped defaults.
     * A cached config uses static fallbacks without evaluating environment variables.
     */
    private function fillMissingNestedDefaults(): void
    {
        $config = $this->config($this->app);
        $shipped = $this->app instanceof CachesConfiguration && $this->app->configurationIsCached()
            ? []
            : require __DIR__.'/../../config/api-keys.php';

        foreach (self::nestedDefaults() as $path => $default) {
            if (! $config->has('api-keys.'.$path)) {
                $config->set('api-keys.'.$path, data_get($shipped, $path, $default));
            }
        }
    }

    private function config(Application $app): ConfigRepository
    {
        return $app->make(ConfigRepository::class);
    }

    private function validatedHashAlgorithm(): string
    {
        $algorithm = $this->config($this->app)->get('api-keys.hash_algorithm', TokenCodecService::DEFAULT_HASH_ALGORITHM);

        if (! in_array($algorithm, TokenCodecService::SUPPORTED_HASH_ALGORITHMS, true)) {
            throw new \InvalidArgumentException('api-keys.hash_algorithm (API_KEYS_HASH_ALGORITHM) must be sha256, sha384 or sha512.');
        }

        return $algorithm;
    }

    /**
     * Validate the legacy accept-until configuration at application start.
     *
     * A bad value fails during boot rather than lazily on first TokenCodecService resolve.
     */
    private function validatedLegacyAcceptUntil(): ?\DateTimeImmutable
    {
        $legacyMatchers = $this->configuredLegacyMatchers();

        $acceptUntil = LegacyCutoffService::parse($this->config($this->app)->get('api-keys.legacy.accept_until'));

        if ($acceptUntil === null && $legacyMatchers !== []) {
            throw new \RuntimeException(
                'api-keys.legacy.accept_until (API_KEYS_LEGACY_ACCEPT_UNTIL) is required when legacy_matchers is non-empty.'
            );
        }

        return $acceptUntil;
    }

    /**
     * Validate `api-keys.max_lifetime_days` at application start.
     *
     * Unset (null or empty) disables the policy. Anything else must be a whole
     * number of days in the supported range, so date arithmetic remains safe.
     */
    private function validatedMaxLifetimeDays(): ?int
    {
        $configured = $this->config($this->app)->get('api-keys.max_lifetime_days');

        if ($configured === null || $configured === '') {
            return null;
        }

        $days = $this->wholeNumber($configured);

        if ($days === null || $days < 1 || $days > self::MAX_LIFETIME_DAYS) {
            throw new \InvalidArgumentException(
                'api-keys.max_lifetime_days (API_KEYS_MAX_LIFETIME_DAYS) must be a whole number of days between 1 and '.self::MAX_LIFETIME_DAYS.', or unset to disable.',
            );
        }

        return $days;
    }

    /**
     * @internal Public only for the package's own commands.
     *
     * @return list<ExpiryRecipientEnum>
     */
    public function configuredExpiryRecipients(): array
    {
        $recipients = $this->config($this->app)->get('api-keys.expiry.recipients');

        if (! is_array($recipients) || ! array_is_list($recipients)) {
            throw new \InvalidArgumentException('api-keys.expiry.recipients must be a list of recipient roles.');
        }

        $roles = [];

        foreach ($recipients as $recipient) {
            $role = is_string($recipient) ? ExpiryRecipientEnum::tryFrom($recipient) : null;

            if ($role === null) {
                throw new \InvalidArgumentException('api-keys.expiry.recipients may only contain owner, issuer or organisation.');
            }

            $roles[] = $role;
        }

        return $roles;
    }

    /** @return list<LegacyTokenMatcherContract|string> */
    private function configuredLegacyMatchers(): array
    {
        $matchers = $this->config($this->app)->get('api-keys.legacy_matchers', []);

        if (! is_array($matchers) || ! array_is_list($matchers)) {
            throw new \InvalidArgumentException('api-keys.legacy_matchers must be a list of matcher classes or instances.');
        }

        foreach ($matchers as $matcher) {
            if ($matcher instanceof LegacyTokenMatcherContract) {
                continue;
            }

            if (! is_string($matcher) || (! $this->app->bound($matcher) && ! is_a($matcher, LegacyTokenMatcherContract::class, true))) {
                throw new \InvalidArgumentException('api-keys.legacy_matchers entries must resolve to LegacyTokenMatcherContract instances.');
            }
        }

        return $matchers;
    }

    /**
     * A setting read raw from the environment must be a whole number from
     * `$minimum` to `$maximum`; a typo such as `twenty` would otherwise be cast to 0
     * and silently switch the setting off.
     *
     * @throws \InvalidArgumentException
     */
    private function assertWholeNumberInRange(string $key, string $envName, int $minimum, int $maximum = PHP_INT_MAX): void
    {
        try {
            $value = $this->wholeNumberSetting($key, $minimum);
        } catch (\InvalidArgumentException) {
            throw new \InvalidArgumentException("{$key} ({$envName}) must be a whole number >= {$minimum}.");
        }

        if ($value > $maximum) {
            throw new \InvalidArgumentException("{$key} ({$envName}) must be at most {$maximum}.");
        }
    }

    /**
     * {@see RotationService::normalizeGraceHours()} turns a grace above the
     * ceiling into 0, so the old secret would stop working at once.
     *
     * @throws \InvalidArgumentException
     */
    private function assertGraceWithinCeiling(): void
    {
        $maximum = $this->wholeNumberSetting('api-keys.rotation_max_grace_hours', 0);

        if ($this->wholeNumberSetting('api-keys.rotation_grace_hours', 0) > $maximum) {
            throw new \InvalidArgumentException("api-keys.rotation_grace_hours (API_KEYS_ROTATION_GRACE_HOURS) must not exceed api-keys.rotation_max_grace_hours (API_KEYS_ROTATION_MAX_GRACE_HOURS), which is {$maximum}.");
        }
    }

    /**
     * The config file reads these from the environment without a cast, so a
     * typo such as `sixty` fails here, named, instead of becoming 0. The
     * checked value is stored back as an int: products read
     * `rotation_grace_hours` and the others as the documented integers.
     *
     * @throws \InvalidArgumentException
     */
    private function storeWholeNumber(string $key, string $envName, int $minimum, int $maximum = PHP_INT_MAX): void
    {
        $this->assertRawVariable($envName, fn (string $raw): bool => $this->wholeNumber($raw) !== null, "{$key} ({$envName}) must be a whole number >= {$minimum}.");
        $this->assertWholeNumberInRange($key, $envName, $minimum, $maximum);
        $this->config($this->app)->set($key, $this->wholeNumberSetting($key, $minimum));
    }

    /**
     * The codec checks the version again when it is built; boot refuses it first.
     *
     * @throws \InvalidArgumentException
     */
    private function assertIssuableTokenVersion(): void
    {
        if (! in_array($this->config($this->app)->get('api-keys.token_version'), TokenCodecService::ISSUABLE_TOKEN_VERSIONS, true)) {
            throw new \InvalidArgumentException('api-keys.token_version must be 1 or 2. Check API_KEYS_TOKEN_VERSION.');
        }
    }

    /**
     * A config published before 0.4 casts these variables, `(int) 'sixty'`
     * and `(int) 'false'` being 0: the value is valid by then, so the
     * variable itself is read too, as written (`env()` would already have
     * turned `false` / `null` into PHP values). Skipped when the environment
     * is not loaded (`config:cache`), where the cached value is all there is.
     *
     * @param  callable(string): bool  $isValid
     *
     * @throws \InvalidArgumentException
     */
    private function assertRawVariable(string $envName, callable $isValid, string $message): void
    {
        $raw = Env::getRepository()->get($envName);

        if (is_string($raw) && ! $isValid($raw)) {
            throw new \InvalidArgumentException($message);
        }
    }

    /**
     * Like {@see storeWholeNumber()} for a switch: `(bool) 'off'` would be true.
     *
     * @throws \InvalidArgumentException
     */
    private function storeBoolean(string $key, string $envName): void
    {
        $this->assertRawVariable($envName, static fn (string $raw): bool => in_array(strtolower($raw), ['true', 'false', '(true)', '(false)', '1', '0'], true), "{$key} ({$envName}) must be true or false.");

        try {
            $this->config($this->app)->set($key, $this->booleanSetting($key));
        } catch (\InvalidArgumentException) {
            throw new \InvalidArgumentException("{$key} ({$envName}) must be true or false.");
        }
    }

    /**
     * @internal Public only for the package's own commands.
     *
     * A switch boot already validated: a boolean, or the `1` / `0` an
     * environment variable gives.
     *
     * @throws \InvalidArgumentException when it is anything else
     */
    public function booleanSetting(string $key): bool
    {
        $value = $this->config($this->app)->get($key);

        return match ($value) {
            true, 1, '1' => true,
            false, 0, '0' => false,
            default => throw new \InvalidArgumentException("{$key} must be true or false."),
        };
    }

    /**
     * Digits only: filter_var() would also accept " 30" and "+30".
     */
    private function wholeNumber(mixed $configured): ?int
    {
        if (is_int($configured)) {
            return $configured;
        }

        if (! is_string($configured) || preg_match('/^(0|[1-9][0-9]*)$/D', $configured) !== 1) {
            return null;
        }

        // Past PHP_INT_MAX the cast would quietly clamp: refused like any other typo.
        return (string) (int) $configured === $configured ? (int) $configured : null;
    }

    /**
     * @param  list<LegacyTokenMatcherContract|string>  $legacyMatchers
     * @return list<LegacyTokenMatcherContract>
     */
    private function resolveLegacyMatchers(Application $app, array $legacyMatchers): array
    {
        $resolved = [];

        foreach ($legacyMatchers as $matcher) {
            if (is_string($matcher)) {
                $instance = $app->make($matcher);

                if (! $instance instanceof LegacyTokenMatcherContract) {
                    throw new \InvalidArgumentException(
                        'api-keys.legacy_matchers entries must resolve to LegacyTokenMatcherContract instances.'
                    );
                }
                $resolved[] = $instance;

                continue;
            }

            $resolved[] = $matcher;
        }

        return $resolved;
    }
}
