<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Exceptions;

use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Qiick\ApiKeys\Enums\KeyRejectionCodeEnum;
use Qiick\ApiKeys\ScopeData;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * @api Fleet RFC 6750 refusals as `{message, error[, scope]}`.
 *
 * HARD RULE: constructors and factories MUST NOT accept or embed the presented
 * token, Authorization header, or key hash. Messages are fixed / translated only;
 * error codes are never translated.
 */
final class ApiKeyRejectionException extends HttpException
{
    /**
     * Container key of the optional message translator. It receives a stable
     * message key and replace map and returns the translated string (error
     * codes stay English machine values).
     *
     * The settings live in the application container, not in static
     * properties: a static would outlive the application in an Octane worker
     * or a queue worker and leak into the next one (F4).
     */
    public const string TRANSLATOR_BINDING = 'api-keys.rejection.translator';

    /**
     * Container key of the RFC 9728 protected-resource metadata URL for Bearer
     * challenges, so OAuth and MCP clients can discover how to get a token.
     * Unbound or null leaves it out.
     */
    public const string RESOURCE_METADATA_URL_BINDING = 'api-keys.rejection.resource-metadata-url';

    /**
     * Sets the translator for the current request or job; it is dropped when
     * Laravel resets the scope. An app-wide translator is a scoped binding of
     * {@see TRANSLATOR_BINDING} in the product's own provider.
     *
     * @param  (callable(string, array<string, string>): string)|null  $translator
     */
    public static function setTranslator(?callable $translator): void
    {
        // false, not null: a null instance would fall back to the binding instead of clearing it.
        Container::getInstance()->instance(self::TRANSLATOR_BINDING, $translator ?? false);
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     */
    private function __construct(
        int $statusCode,
        string $message,
        private readonly KeyRejectionCodeEnum $rejectionCode,
        private readonly ?string $requiredScope = null,
        array $headers = [],
        private readonly bool $shouldCountAsFailedGuess = false,
    ) {
        parent::__construct($statusCode, $message, null, $headers);
    }

    /**
     * Overrides the URL for the current request or job: the provider binds the
     * key as scoped, so the override is dropped when Laravel resets the scope
     * (the next Octane request, the next queued job) and the configured URL
     * applies again.
     *
     * @throws \InvalidArgumentException when the URL is not an absolute https URL that
     *                                   is safe inside a quoted header parameter
     */
    public static function setResourceMetadataUrl(?string $url): void
    {
        Container::getInstance()->instance(self::RESOURCE_METADATA_URL_BINDING, self::checkedResourceMetadataUrl($url) ?? false);
    }

    /**
     * @throws \InvalidArgumentException when the URL is not an absolute https URL that
     *                                   is safe inside a quoted header parameter
     */
    public static function checkedResourceMetadataUrl(?string $url): ?string
    {
        $isSafe = $url === null || (
            str_starts_with($url, 'https://')
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && strpbrk($url, "\"\\\r\n") === false
        );

        if (! $isSafe) {
            throw new \InvalidArgumentException('The resource metadata URL must be an absolute https URL.');
        }

        return $url;
    }

    /**
     * What the current application bound under `$binding`, or null.
     */
    private static function boundSetting(string $binding): mixed
    {
        $container = Container::getInstance();

        return $container->bound($binding) ? $container->make($binding) : null;
    }

    public static function invalidToken(?string $message = null): self
    {
        return self::tokenRejection(KeyRejectionCodeEnum::InvalidToken->value, $message);
    }

    /** A verified secret can have an unusable binding without being a failed guess. */
    public static function invalidCredentialBinding(): self
    {
        return self::tokenRejection(KeyRejectionCodeEnum::InvalidToken->value, shouldCountAsFailedGuess: false);
    }

    /** RFC 6750 §3.1 omits the challenge error when credentials are absent. */
    public static function missingToken(): self
    {
        // Keep the JSON code stable and count the refusal in the failed-attempt limiter.
        return self::tokenRejection(null);
    }

    private static function tokenRejection(?string $challengeError, ?string $message = null, bool $shouldCountAsFailedGuess = true): self
    {
        return new self(
            401,
            $message ?? self::translate('api_keys.invalid_token', 'The API key is not valid.'),
            KeyRejectionCodeEnum::InvalidToken,
            null,
            ['WWW-Authenticate' => self::challenge($challengeError)],
            $shouldCountAsFailedGuess,
        );
    }

    /**
     * @throws \InvalidArgumentException when `$scope` is not a scope atom: it goes
     *                                   into the `WWW-Authenticate` header verbatim,
     *                                   so a quote or CRLF would inject into it
     */
    public static function insufficientScope(string $scope): self
    {
        self::assertScopeAtom($scope);

        return new self(
            403,
            self::translate(
                'api_keys.insufficient_scope',
                'The API key lacks the :scope scope.',
                ['scope' => $scope],
            ),
            KeyRejectionCodeEnum::InsufficientScope,
            $scope,
            ['WWW-Authenticate' => self::challenge('insufficient_scope', $scope)],
        );
    }

    /**
     * The key holds no usable scope. When the request required one, it is named
     * like in {@see insufficientScope()}, so the client knows what to ask for.
     *
     * @throws \InvalidArgumentException when `$requiredScope` is not a scope atom
     */
    public static function noUsableScopes(?string $requiredScope = null): self
    {
        if ($requiredScope !== null) {
            self::assertScopeAtom($requiredScope);
        }

        return new self(
            403,
            self::translate('api_keys.no_usable_scopes', 'The API key holds no scopes.'),
            KeyRejectionCodeEnum::InsufficientScope,
            $requiredScope,
            ['WWW-Authenticate' => self::challenge('insufficient_scope', $requiredScope)],
        );
    }

    public static function ipNotAllowed(): self
    {
        // No WWW-Authenticate: fleet contract for ip_not_allowed.
        return new self(
            403,
            self::translate(
                'api_keys.ip_not_allowed',
                'API key is not allowed from this IP address.',
            ),
            KeyRejectionCodeEnum::IpNotAllowed,
        );
    }

    public static function requestNotAllowed(): self
    {
        // No WWW-Authenticate: same shape as ip_not_allowed (the maintainer, 2026-11-22).
        return new self(
            403,
            self::translate(
                'api_keys.request_not_allowed',
                'API key is not allowed for this request.',
            ),
            KeyRejectionCodeEnum::RequestNotAllowed,
        );
    }

    /**
     * 503 when the attempt store behind the rate limits is down: the request
     * fails closed, and the client may retry.
     */
    public static function serviceUnavailable(): self
    {
        return new self(
            503,
            self::translate('api_keys.service_unavailable', 'API key verification is temporarily unavailable.'),
            KeyRejectionCodeEnum::ServiceUnavailable,
        );
    }

    /**
     * 429 with Retry-After and optional X-RateLimit-* headers.
     *
     * `$resetAfterSeconds` populates `X-RateLimit-Reset` when provided.
     */
    public static function rateLimited(
        int $retryAfterSeconds,
        ?int $limit = null,
        ?int $remaining = null,
        ?int $resetAfterSeconds = null,
    ): self {
        $headers = ['Retry-After' => (string) $retryAfterSeconds];

        if ($limit !== null) {
            $headers['X-RateLimit-Limit'] = (string) $limit;
        }

        if ($remaining !== null) {
            $headers['X-RateLimit-Remaining'] = (string) $remaining;
        }

        if ($resetAfterSeconds !== null) {
            $headers['X-RateLimit-Reset'] = (string) $resetAfterSeconds;
        }

        return new self(
            429,
            self::translate('api_keys.too_many_requests', 'Too many requests.'),
            KeyRejectionCodeEnum::RateLimitExceeded,
            null,
            $headers,
        );
    }

    public function errorCode(): string
    {
        return $this->rejectionCode->value;
    }

    /** Whether the failed-attempt limiter should charge this rejection. */
    public function shouldCountAsFailedGuess(): bool
    {
        return $this->shouldCountAsFailedGuess;
    }

    public function render(): JsonResponse
    {
        $payload = [
            'message' => $this->getMessage(),
            'error' => $this->rejectionCode->value,
        ];

        if ($this->requiredScope !== null) {
            $payload['scope'] = $this->requiredScope;
        }

        return new JsonResponse($payload, $this->getStatusCode(), $this->getHeaders());
    }

    /**
     * @return array{status: int, error: string, message: string, scope: ?string}
     */
    public function __debugInfo(): array
    {
        return [
            'status' => $this->getStatusCode(),
            'error' => $this->rejectionCode->value,
            'message' => $this->getMessage(),
            'scope' => $this->requiredScope,
        ];
    }

    /**
     * A scope goes into the `WWW-Authenticate` header verbatim, so only a scope atom
     * ({@see ScopeData::PATTERN}) may: a quote or CRLF would inject into the header.
     *
     * @throws \InvalidArgumentException
     */
    private static function assertScopeAtom(string $scope): void
    {
        if (ScopeData::tryFromString($scope) === null) {
            throw new \InvalidArgumentException('The required scope must be a scope atom such as items:read.');
        }
    }

    /**
     * RFC 6750 §3 challenge with a realm for absent credentials or an error for
     * rejected credentials, followed by any scope and resource metadata.
     * Scopes are checked by assertScopeAtom() and the URL on the way in, so
     * neither can break out of its quotes.
     */
    private static function challenge(?string $error, ?string $scope = null): string
    {
        $challenge = $error === null ? 'Bearer realm="api-keys"' : 'Bearer error="'.$error.'"';

        if ($scope !== null) {
            $challenge .= ', scope="'.$scope.'"';
        }

        $resourceMetadataUrl = self::boundSetting(self::RESOURCE_METADATA_URL_BINDING);

        // Only setResourceMetadataUrl() writes the binding, after checking the URL.
        if (is_string($resourceMetadataUrl)) {
            $challenge .= ', resource_metadata="'.$resourceMetadataUrl.'"';
        }

        return $challenge;
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function translate(string $key, string $fallback, array $replace = []): string
    {
        $message = $fallback;

        $translator = self::boundSetting(self::TRANSLATOR_BINDING);

        if (is_callable($translator)) {
            $translated = $translator($key, $replace);
            $message = is_string($translated) ? $translated : $fallback;
        }

        foreach ($replace as $search => $value) {
            $message = str_replace(':'.$search, $value, $message);
        }

        return $message;
    }
}
