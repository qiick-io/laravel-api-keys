<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/assets/header-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset=".github/assets/header-light.svg">
    <img alt="laravel-api-keys: API keys for Laravel: tokens, scopes, RFC 6750" src=".github/assets/header-light.svg" width="100%">
  </picture>
</p>

# qiick/laravel-api-keys

[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/qiick-io/laravel-api-keys/badge)](https://scorecard.dev/viewer/?uri=github.com/qiick-io/laravel-api-keys)
[![Packagist](https://img.shields.io/packagist/v/qiick/laravel-api-keys?include_prereleases)](https://packagist.org/packages/qiick/laravel-api-keys)

PHPStan at `max` and the existing CI checks cover PHP. CodeQL covers GitHub Actions and JavaScript/TypeScript.

Contract-only API key mechanics for qiick Laravel products: issue, parse, verify, scopes, IP allowlist, rotation, and RFC 6750 refusals.

## What it is / who it is for / not for

**What it is.** Token issue, parse and verify, fail-closed scopes, IP allowlist, RFC 6750 refusals in the fleet error format, rotation grace, usage throttle, audit `api_key_id`, and test helpers.

**Who it is for.** qiick Laravel products that issue API keys and want the hashing, scope and refusal mechanics in one package.

**Who it is not for.** Products own Eloquent models, migrations, permissions, scope enums, tenancy, and HTTP middleware. This package does not register middleware; it does register `api-keys:notify-expiring` (bind `ExpiryRecipientResolverContract`).

## Status

This package is a 1.0 release candidate. Follow the README for your
installed tag and read the upgrade notes before moving an existing integration
forward. [UPGRADING.md](./UPGRADING.md)

## Requirements

- PHP `^8.4`
- Illuminate components `^12.77 || ^13.0`

## Installation and quick start

1. Until `1.0.0`: `composer require qiick/laravel-api-keys:^1.0@rc`, then run
   `php artisan vendor:publish --tag=api-keys-config`. Set
   `API_KEYS_PRODUCT_PREFIX` to your three-letter product code.
2. Copy the [create-table migration stub](database/stubs/create_api_keys_table.php.stub)
   into your product's `database/migrations` directory as a dated
   `create_api_keys_table.php` migration. It expects UUID `principals.id` and
   bigint `users.id` tables. For a beta table that already exists, follow the
   [beta upgrade steps](UPGRADING.md#upgrading-from-a-beta). Run the product
   migrations on your development database, then run `php artisan api-keys:check`.
3. Implement `ApiKeyRecordContract` on your `ApiKey` Eloquent model or a model
   adapter. Return the public UUID from `publicId()`, the exact stored
   organisation UUID from `organisationId()`, and the display name from
   `name()`. Map the row fields in the [reference schema](docs/reference-schema.md)
   to their contract getters. Use `immutable_datetime` casts for dates and
   give the package the three JSON columns through `getRawOriginal()`.
4. Bind your repository, authorization policy and scope vocabulary in your
   app service provider. The repository looks up both current and grace
   prefixes. Its `findByPublicId()` resolves the key when mail or database
   notifications render. Use the UTC window and claim statements in the
   [repository contract](src/Contracts/ApiKeyRepositoryContract.php).

A model adapter can read the sensitive columns without exposing them through
Eloquent serialization. For example, these methods belong on the product's
`ApiKeyRecordContract` implementation.

```php
protected $hidden = ['key_hash', 'previous_key_hash', 'expiry_notice_claim_token'];

public function name(): string
{
    return $this->getAttribute('name');
}

public function rawScopes(): mixed
{
    return $this->getRawOriginal('scopes');
}
```

```php
$this->app->bind(ApiKeyRepositoryContract::class, ProductApiKeyRepositoryService::class);
$this->app->bind(KeyAuthorizerContract::class, ProductApiKeyPolicy::class);
$this->app->bind(ScopeVocabularyContract::class, ProductScopeVocabularyService::class);
```

In the product's authentication middleware, resolve the organisation by its
immutable lowercase UUID from verified route context. If an organisation-scoped
route has no organisation parameter, derive the UUID from the stored credential
binding and authenticate lookup misses as described in the
[credential perimeter contract](docs/reference-schema.md#credential-perimeter).
Keep the perimeter requirement enabled for organisation-scoped routes.

```php
$context = KeyContextService::fromRequest($request, organisationId: $organisationId);
$requiredScope = new ScopeData('items', 'read');
$result = $authenticator->authenticate(
    $bearerTokenService->fromRequest($request) ?? '',
    $context,
    $requiredScope,
);

$authenticatedOrganisationId = $result->record->organisationId();
if ($authenticatedOrganisationId === null || $authenticatedOrganisationId !== $organisationId) {
    throw ApiKeyRejectionException::invalidCredentialBinding();
}
```

Here `$authenticator` and `$bearerTokenService` are the injected
`ApiKeyAuthenticationService` and `BearerTokenService`. Render
`ApiKeyRejectionException` using the [error format](docs/error-codes.md).
Apply the live credential perimeter to the protected queries within the verified
organisation UUID. An installation key with a null `organisation_id` cannot
authorize any organisation-scoped query, even if authentication succeeds.
Issue a test credential with the [issuance recipe](#max-key-lifetime) and
verify that a request with its bearer token reaches the protected route and
that a request without credentials receives HTTP 401.

In an application with Laravel Boost, run `php artisan boost:install` and select the package when prompted to install its [guidelines](resources/boost/guidelines/core.blade.php) and [skill](resources/boost/skills/qiick-api-keys-protect-route/SKILL.md).

## Threat model (short)

| Topic | Contract |
| --- | --- |
| Proxies | `KeyContextData::ip` / `ClientIpService::from` MUST use `Request::ip()` only after `TrustProxies` is configured correctly. Never pass raw `X-Forwarded-For` / `X-Real-IP` from untrusted clients. |
| Enumeration | Format-miss and hash-miss return the **same** `401 invalid_token` body/headers. A dummy `hash_equals` runs when no candidates match. Pre-auth `FailedAttemptLimiterService` is default-on in recipes. The public `key_prefix` is non-secret by design. |
| Failed-attempt limiter | Buckets IPv4 by `/32` and IPv6 by `/64`. IPv4-mapped (`::ffff:a.b.c.d`) expands to dotted IPv4 before bucketing (same path as `IpAllowlistService`). Null/empty/unparseable client IPs **skip** the limiter (never share one bucket — that would lock out everyone behind a misconfigured proxy). Repository/infra exceptions are **not** counted. The limiter counts only failed guesses, so valid requests in flight never take a slot. Once the bucket is full, a guess over the limit **and** a correct key are both answered HTTP 429, subject to the cache store under [Quotas](#quotas-minute--day--month). Shared egress / NAT: many clients behind one public IP share one bucket and can lock each other out; keep the recipe default **on** (20/min) and raise only with a clear threat model. Wire after `TrustProxies` so `KeyContextData::ip` is the real client, not the LB. An IPv6 /64 per bucket leaves an attacker holding a /48 65,536 buckets: pass `maxPerMinutePerIpv6Slash48` (at least 1) for a second tier over the whole /48. |
| Redaction | Presented tokens / Bearer values MUST NEVER appear in exception messages, JSON bodies, logs, telemetry, activity properties, or `__debugInfo`. |
| Scopes | Fail-closed: whitespace, wrong case, duplicates, or non-vocabulary values → empty set → `403 insufficient_scope` (never 401). |
| Audit | Activity under a key carries `api_key_id` = the key’s **public UUID** via `ApiKeyAuditService::withApiKeyId` (never the internal bigint; lowercase UUID; rejects non-UUID, nil UUID, and a conflicting existing `api_key_id`). |
| Rotation | `RotationService::rotate` refuses revoked/expired keys, `oauth_grant` rows, and unknown prefixes; negative or above-max grace → 0 (max default 168h); a `rotation_grace_hours` that is not digits or is above `rotation_max_grace_hours` fails at boot. A new expiry must be in the future. Legacy prefixes migrate to a **fresh canonical** token; with grace > 0, `previous_key_prefix` keeps the old token findable through the normal window. Products **must** `lockForUpdate` and write every returned field unconditionally (including `previous_key_prefix`, `last_rotated_at`, `token_version`). |
| Expiry claim lease | `api-keys:notify-expiring` claims with `expiry_notice_claimed_at` (app/worker clock, not DB `NOW()`), then stamps `expiry_notified_at` after send. Default lease is **900** s (`API_KEYS_EXPIRY_CLAIM_LEASE_SECONDS`). Keep worker clocks on shared NTP UTC — skew can reclaim a live claim early. Keep the lease above worst-case send latency — an in-flight send longer than the lease can be reclaimed and produce a **double notice**. |

## Token shape

`{product}_{live|test}_{id}{secret}` — three-letter product prefix, 8-character
public id, 32-character secret (A–Za–z0–9). **Version 2** (default) appends a
6-character base62 CRC32 checksum (GitHub construction); version 1 stays
accepted. The row stores a tagged digest of the **full** plaintext including
the checksum and records its `token_version` and `hash_algorithm`. Issuance
defaults to SHA-256. Set `API_KEYS_HASH_ALGORITHM` to `sha384` or `sha512` to
change new writes. Readers accept all three tagged digest algorithms and
legacy bare SHA-256. Each slot verifies in its own format
([decision](docs/decisions/2026-12-01-self-describing-key-digests.md)).

Scanner regex (product prefix `ppp`):

```text
\bppp_(?:live|test)_[A-Za-z0-9]{40}(?:[A-Za-z0-9]{6})?\b
```

See [docs/reference-schema.md](./docs/reference-schema.md) for the full column list.

## Quotas (minute / day / month)

`rate_limit_per_minute`, `rate_limit_per_day`, and `rate_limit_per_month` are
enforced as **fixed windows** opened by their first hit (decay 60 s /
86_400 s / 2_592_000 s). They are not calendar day or calendar month buckets.
A refusal carries `Retry-After`, `X-RateLimit-Limit`, `X-RateLimit-Remaining`
and `X-RateLimit-Reset`; `X-RateLimit-Reset` is the number of **seconds** until
the window resets (like `Retry-After`), not an epoch timestamp.
Each stored limit must be a positive integer or null. A null minute limit
uses the package default, and null day and month limits omit those windows.
A stored zero or negative limit refuses the key with `403 request_not_allowed`.
`API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE` tunes the package default within
1–6,000 requests per minute. It defaults to 60.

When `KeyAuthorizerContract::rateLimit()` supplies decisions, a null
`maxAttempts` makes that bucket unlimited. A non-positive value throws
`InvalidArgumentException` when constructing the decision. An empty decision
list uses the record limits and the package minute default.

The default limiter reserves room atomically in each fixed window. A full window
returns HTTP 429 with the time remaining in that window. If a later quota refuses
the request, earlier reservations are refunded while their original windows
are live. A refund leaves the window deadline in place even at zero hits.

The limiter uses the cache store in `api-keys.cache_store`
(`API_KEYS_CACHE_STORE`, with the default store used when unset). In production,
use Redis, the database cache on MySQL or PostgreSQL, or a store with shared
cache locks such as Memcached or DynamoDB. A file cache coordinates only
workers sharing its filesystem. SQLite requires `transaction_mode => 'IMMEDIATE'`
(PHP 8.4+) and a `busy_timeout` for concurrent writes.

[The security guide](docs/security.md) describes the store requirements.

### Give the quotas their own store

`php artisan cache:clear` and `optimize:clear` empty the default cache store,
and upgrade scripts often run them. On the default store, each run gives every
key a fresh day and month quota, lifts failed-attempt lockouts and repeats the
legacy-format warnings. Set `API_KEYS_CACHE_STORE=api_keys` and define that store in
`config/cache.php` on its own database table:

```php
'api_keys' => [
    'driver' => 'database',
    'connection' => env('DB_CACHE_CONNECTION'),
    'table' => 'api_key_cache',
],
```

```php
Schema::create('api_key_cache', function (Blueprint $table): void {
    $table->string('key')->primary();
    $table->mediumText('value');
    $table->bigInteger('expiration')->index();
});
```

The store takes its locks in Laravel's `cache_locks` table on the same connection.
Create that table too if you use a separate connection. With Redis, use a
connection with its own `database` number in `config/database.php`, because
clearing a Redis store empties its whole database. A different cache prefix
does not protect the entries.

A database store keeps an expired row until the same key is read again, so the
package schedules `api-keys:prune-quotas` every hour, on one server. It deletes the
expired rows of the quota table in chunks of 1,000 and does nothing on other stores.
Run Laravel's scheduler, or call the command yourself. With `--dry-run` it only
counts. If the quotas share the default cache table, it also deletes the expired
rows of the application, which the cache can no longer read. To use your own schedule, set
`quotas.schedule` to `false` in `config/api-keys.php`. Redis, Memcached and
DynamoDB expire entries themselves.

`api-keys:check` warns when a cache clear would reach this store, except in the
`testing` environment. The warning does not change the exit code.

Boot does not resolve the store, so artisan keeps working. Run
`php artisan api-keys:check` in the deploy pipeline. It prints the active
limiter and exits 1 on invalid settings or if its cache store cannot keep or
lock attempt windows. It inspects the bound cache limiter's store, including
memoized and failover backing stores. It rejects `array` when the Laravel
environment is exactly `production` and warns about `file` and about SQLite
that is in memory or lacks the settings above.
If the store fails or does not count an attempt at request time, the
authenticator answers `503 service_unavailable`.

To count on another store or connection than `api-keys.cache_store`, bind your own:

```php
$this->app->singleton(AttemptLimiterContract::class, fn () => new CacheAttemptLimiterService(Cache::store('redis')));
```

## Expiry notices (claim lease)

`api-keys:notify-expiring` selects upcoming expiries with
`now < expires_at <= now + notice_days`, using UTC bounds. A zero-day window
selects none. It takes a CAS lease on `expiry_notice_claimed_at`
before sending, with a fresh random `expiry_notice_claim_token`, for the
`expires_at` it selected, while the key is still non-revoked. It stamps `expiry_notified_at` only after a
successful send, and only while the row still holds that token and expiry (see
`ExpiryNoticeClaimSqlService`). A run whose lease expired therefore cannot mark or
release the next run's claim, and a key rotated in between is not stamped as
notified for its new expiry. The lease cutoff is computed from the worker's
`ClockContract` just before each claim.

The default notices use the mail and database channels, and the package ships no
`notifications` table. Create Laravel's before you schedule the command:

```bash
php artisan make:notifications-table
php artisan migrate
```

If your notifiable models have UUID or ULID keys, change `morphs` to `uuidMorphs`
or `ulidMorphs` in that migration first. To skip the table, set your own
notification classes in `api-keys.expiry.notification` and
`api-keys.legacy.warning_notification`.

A failed send is printed and retried by the next run. A database error while
recording or releasing one notice is printed, counted as a failure, and does not
stop the run. A notice that was sent but not recorded can go out again
after its lease. The command exits 1 when
expiry notices or legacy-format warnings were due and every one of them failed,
so monitor its exit code.

Two operational risks (accepted as documented nits after #18):

1. **Clock skew.** Workers whose clocks disagree can reclaim a claim that is
   still live on another host. Run every notify worker on NTP-synced UTC.
2. **Send longer than the lease.** If delivery (mail, queue, webhook) exceeds
   `api-keys.expiry.claim_lease_seconds` (default **900**), another worker can
   win the CAS and send a second notice. Raise the lease, or keep sends short.

The legacy-format warning (`warn_days_before` ahead of the cut-off) follows the same protocol with the same lease,
through `LegacyFormatWarningGateContract` (cache-backed by default): recipients are
resolved first, so a key with no recipient yet stays claimable; a failed send
releases the lease (only its owner can: the lease is a cache lock with an
owner token) and the next run retries; a worker that dies mid-send
leaves a lease that lapses after `claim_lease_seconds`; a sent warning is
marked permanently and never repeats. The gate uses `api-keys.cache_store`, which must
be shared by all workers and [survive a cache clear](#give-the-quotas-their-own-store).

For a custom notification that implements `ShouldQueue`, the worker resolves
recipients again and takes the lease at delivery time. Each notice uses one
job with the notification's shared connection, queue, delay and middleware.
If the job exhausts its retries, a later command run can schedule the notice
again. Jobs that run after the notice was marked sent skip delivery. Channels
can succeed independently, so a failed multi-channel send can repeat an
earlier channel on retry.

The command reports synchronous delivery in its `Expiry notices sent` and
`Legacy-format warnings sent` summaries, including queueable notifications
that run on Laravel's `sync` driver. When a notification implements
`ShouldQueue`, a separate `queued` line counts notices dispatched to
asynchronous connections.

## Max key lifetime

`api-keys.max_lifetime_days` (`API_KEYS_MAX_LIFETIME_DAYS`) is enforced on
rotation by the default `ConfigLifetimePolicy`: `RotationService` refuses an
expiry later than now + that many days, or no expiry at all. Unset disables
it. Any other value must be a whole number in 1–36,500. Invalid values (`0`, `30abc`,
`thirty`) fails at boot instead of being silently cast. Bind your own
`Contracts\LifetimePolicyContract` to replace the default.

Issuance is product-owned (`TokenCodecService::issue()` persists nothing), so check the
policy before inserting a new key. `assertAllows()` also refuses an expiry that
is not in the future. Rotation applies the same rules:

```php
$expiresAt = $request->date('expires_at')?->utc()->toImmutable();

LifetimeAssertionService::assertAllows(app(LifetimePolicyContract::class), $expiresAt, $clock->now());

$token = $codec->issue();
ApiKey::create([
    // Product-owned public UUID, display name, owner, boundary, ceiling and scopes.
    'expires_at' => $expiresAt,
    'key_prefix' => $token->keyPrefix,
    'key_hash' => $token->keyHash,
    'hash_algorithm' => $token->hashAlgorithm,
    'token_version' => $token->tokenVersion,
]);
```

## Exposed keys

`Contracts\CompromisedKeyRevokerContract` is the seam for automatic revocation when a
key is reported exposed (a secret-scanning partner callback, a manual report).
The package ships no scanner adapter (dated decision in `docs/decisions`).
The product verifies the scanner's request, then revokes and announces it.
Recording `exposed_at` blocks both the current secret and any secret still in
rotation grace, even before revocation completes.

```php
final class RevokeExposedKey implements CompromisedKeyRevokerContract
{
    public function revokeExposed(ApiKeyRecordContract $record, string $exposureSource, DateTimeImmutable $exposedAt): void
    {
        $exposedAt = $exposedAt->setTimezone(new DateTimeZone('UTC'));
        ApiKey::query()->whereKey($record->id())->update([
            'exposed_at' => $exposedAt,
            'exposure_source' => $exposureSource,
            'revoked_at' => $exposedAt,
            'revocation_reason' => ApiKeyRevocationReasonEnum::Exposure->value,
        ]);

        event(new ApiKeyExposedEvent($record->publicId(), $exposureSource, $exposedAt, $record->organisationId()));
    }
}
```

## Rotation (product persistence)

```php
DB::transaction(function () use ($key, $codec, $clock, $rotationService, $newExpiresAt) {
    $locked = ApiKey::query()->whereKey($key->id)->lockForUpdate()->firstOrFail();
    $rotation = $rotationService->rotate($locked, $codec, $clock, config('api-keys.rotation_grace_hours'), newExpiresAt: $newExpiresAt);

    // Write every field unconditionally (nulls when grace is 0;
    // previous_key_prefix is set when migrating a legacy prefix with grace).
    $locked->forceFill([
        'key_prefix' => $rotation->newKeyPrefix,
        'key_hash' => $rotation->newKeyHash,
        'hash_algorithm' => $rotation->hashAlgorithm,
        'previous_key_hash' => $rotation->previousKeyHash,
        'previous_key_valid_until' => $rotation->previousKeyValidUntil,
        'previous_key_prefix' => $rotation->previousKeyPrefix,
        'last_rotated_at' => $rotation->lastRotatedAt,
        'token_version' => $rotation->tokenVersion,
        'expires_at' => $rotation->expiresAt,
    ]);

    if ($rotation->shouldResetExpiryNotice) {
        $locked->forceFill([
            'expiry_notified_at' => null,
            'expiry_notice_claimed_at' => null,
            'expiry_notice_claim_token' => null,
        ]);
    }

    $locked->save();

    return $rotation; // show newPlainText once
});
```

To renew a key, pass the new expiry as `newExpiresAt`. Persist the expiry and
reset its notices with the secret in the same row update. Preserve the existing
notice state when the expiry is unchanged.

`RotationService` forces zero grace for a key marked exposed. Keep the marker
set during rotation, then clear it in the same write as the returned digest and
the three null grace fields. If the compromise has not been recorded on the
key, pass zero grace hours explicitly.

## IP allowlist

`IpAllowlistService::allows($ip, $stored)`: null/empty → allow all; non-list or
non-string entries → deny; zone-id client IPs (`fe80::1%eth0`) → deny.
IPv4-mapped forms (`::ffff:a.b.c.d`) expand to dotted IPv4 before
`IpUtils::checkIp` (mapped CIDR prefixes longer than 96 subtract 96, and
`/96` or shorter fails closed); `::1` / `::` stay IPv6.
Prefix out of range (IPv4 0–32, IPv6 0–128) fails closed.
`ClientIpService::from($request)` is `Request::ip()` only (configure TrustProxies).

## Scopes

Atoms match `^[a-z][a-z0-9-]*:(read|write)$` exactly (no trim/case-fold).
`ScopeSetData::parseStored` is fail-closed: unknown, duplicate, whitespace, or
non-list input → empty set. `write` satisfies `read` on the same resource;
highest-per-resource drops a sibling `read` when `write` is present.
The 1.x grammar is `<resource>:read` or `<resource>:write`. Removing a scope
from the product vocabulary invalidates the usable scope set of every key
that still holds it.

## Evaluation order

Extract the bearer first (`BearerTokenService`: no trim; case-insensitive
`Bearer`), then call
`ApiKeyAuthenticationService::authenticate($presentedToken, $context, $requiredScope)`:

1. Pre-auth `FailedAttemptLimiterService` (IPv4 `/32`, IPv6 `/64`; default 20/min in
   recipes): a full bucket refuses at once. Unusable token refusals count
   against it, including a correct secret for an expired or revoked key.
   A matched key with a refused credential binding keeps its 401 without a
   counter hit. Attempts over the limit receive `429` →
2. Token format (`TokenCodecService::prefixOf`, including legacy matchers when configured) →
3. Lookup by `key_prefix` / `previous_key_prefix`. Exclude candidates outside the
   IP allowlist before inspecting their secrets, grace, or other credential state.
   A denied candidate answers like a lookup miss and counts as a failed attempt →
4. `hash_equals` against the current digest or a previous digest still in grace
   (dummy compare when no candidate remains; row `hash_algorithm`) →
5. Refuse `credential_kind = oauth_grant` as `401 invalid_token` →
6. Revoked / marked exposed / expired / unknown `token_version` →
7. Exact organisation and valid credential binding, then actor
   (`KeyAuthorizerContract::authorizeActor`); the credential being valid,
   a full failed-attempt bucket still answers `429` →
8. Request restrictions (`KeyRestrictionsData` / `RequestRestrictionsService`;
   malformed or denied → `403 request_not_allowed`; scheme/host compared
   case-insensitively). Origin wildcards must sit on a registrable domain:
   `*.example.com` yes; `*.com`, `*.co.uk`, `*.github.io` (anyone can register
   a sibling there) no, per a bundled snapshot of the Public Suffix List.
   `new RequestRestrictionsData(...)` validates its own lists
   and throws `InvalidArgumentException` on a pattern the evaluator would not
   understand, so a hand-built instance cannot fail open →
9. Scopes: expand → owner ceiling via `scopesCreatorMayGrant` on the **record**
   (the product decides ownerless/creator-less keys; write may demote to
   read) → collapse highest-per-resource → required scope / `authorizeScopes` →
10. Live credential perimeter (`authorizeCredentialCeiling` receives the
    requested scope and the narrowed scope set for bound keys),
    followed by resource restrictions (`authorizeResources` when `restrictions.resources`
    is non-empty; denial → `403 request_not_allowed`) →
11. Validate stored quotas, then enforce the product's
    `KeyAuthorizerContract::rateLimit()` decisions or the row's minute, day and
    month limits through `AttemptLimiterContract` →
12. Usage record (`ApiKeyUsageService` throttle; `last_used_user_agent`; write
    failures are reported, not thrown).

See the [credential perimeter contract](docs/reference-schema.md#credential-perimeter)
for Access-backed keys, tenant boundaries and the product's protected queries.

### Wiring the failed-attempt limiter

The package binds `FailedAttemptLimiterService` on the bound `AttemptLimiterContract`, sized by
`api-keys.failed_attempts_per_minute` (`API_KEYS_FAILED_ATTEMPTS_PER_MINUTE`,
1–600 per minute, default 20). Pass it to the authenticator. A product can
bind its own limiter to add the IPv6 /48 tier.

```php
$auth = new ApiKeyAuthenticationService(
    // ...
    failedAttemptLimiter: app(FailedAttemptLimiterService::class),
);
```

`php artisan api-keys:check` also builds the token codec, so an empty
`product_prefix`, a `token_version` other than 1 or 2, or an `environment` other
than `live`/`test` fails the deploy check.

Pass `KeyContextData::ip` from `ClientIpService::from($request)` after configuring
[Laravel's trusted proxies](https://laravel.com/docs/13.x/requests#configuring-trusted-proxies).
Requests with missing or invalid client addresses share one failure bucket and
receive `429` when it fills. Valid addresses have their own buckets.
Clients behind CGNAT / shared office egress share one IPv4 bucket — tune `maxPerMinute`
up only if false lockouts outweigh credential-stuffing risk.

Refusals are `ApiKeyRejectionException`: `401 invalid_token` and `403 insufficient_scope`
carry RFC 6750 `WWW-Authenticate`. The authenticator uses the generic `invalid_token`
for IP denials. The frozen `ipNotAllowed()` factory is available for product-owned
paths that return `403 ip_not_allowed`. That response, `403 request_not_allowed`, and rate-limit responses
omit `WWW-Authenticate`. Pass an empty string to the authenticator when
the extractor returns `null`. This case uses `ApiKeyRejectionException::missingToken()`
and challenges with `Bearer realm="api-keys"` without an `error` parameter
(RFC 6750 §3.1). The JSON still carries `invalid_token` and the failed-attempt
limiter still counts the refusal. Every `insufficient_scope` names the scope the
request required (`scope="items:write"`, and `scope` in the JSON) when there is
one. With `api-keys.resource_metadata_url` set to your RFC 9728
protected-resource metadata (absolute https), Bearer challenges also carry
`resource_metadata="<url>"`, as the MCP authorization spec asks. When the
configured attempt store fails, the request fails closed as `503 service_unavailable` (the cause goes to
the exception reporter), never a bare 500. Format-miss and hash-miss share the same
body/headers. Presented tokens are `#[SensitiveParameter]` and never appear in
messages, `render()`, `__debugInfo`, JSON, or serialize output.

## Legacy matchers (product-owned)

The package ships the `LegacyTokenMatcherContract` contract and registration point only —
no product-specific matcher classes. Boot **fails** when `api-keys.legacy_matchers`
is non-empty without an **absolute** ISO-8601 timestamp with offset (`DATE_ATOM`)
or UTC `Z` (`API_KEYS_LEGACY_ACCEPT_UNTIL` / `api-keys.legacy.accept_until`), for
example `2027-01-01T00:00:00Z` or `2027-01-01T00:00:00+00:00`. Relative strings
(`now`, `tomorrow`, `+10 years`) and date-only values are rejected.

`TokenCodecService::prefixOf($token, $now)` / `legacyMatcherFor($token, $now)` require `$now`.
A matcher is used only when `isAccepting($now) && now < min(config, acceptUntil())`
(exactly-at = rejected). Matcher output must be a **strict** prefix leaving at least
`max(20, matcher->secretLength())` characters (Externa `ek_` secret = **31**).
`prefixOf` must also recognise the bare stored `key_prefix` so rotation can migrate
the row. `legacyMatcherFor` returns null for canonical tokens.

Dispatch `Events\ApiKeyLegacyTokenUsedEvent` only after **successful** authentication, using
`AuthenticationResultData::$legacyMatcherClass`:

```php
// Product-owned matcher (example shape only — not shipped by this package):
// ek_ + 9 alnum public id + 31 alnum secret (real Externa format)
final class EkLegacyTokenMatcher implements LegacyTokenMatcherContract { /* ... */ }

// config/api-keys.php
'legacy_matchers' => [EkLegacyTokenMatcher::class],
'legacy' => [
    // Absolute ISO-8601 with offset (DATE_ATOM) or UTC Z — not "tomorrow" / "+10 years"
    'accept_until' => env('API_KEYS_LEGACY_ACCEPT_UNTIL'), // e.g. 2027-01-01T00:00:00Z
],

$result = $authenticator->authenticate($presented, $context);
if ($result->legacyMatcherClass !== null) {
    event(new ApiKeyLegacyTokenUsedEvent(
        apiKeyId: $result->record->publicId(),
        keyPrefix: $result->record->keyPrefix(),
        matcherClass: $result->legacyMatcherClass,
        acceptUntil: $matcherAcceptUntil,
        organisationId: $result->record->organisationId(),
    ));
}
event(new ApiKeyAuthenticatedEvent(
    $result->record->publicId(), // the public UUID, never the internal row id
    $result->record->keyPrefix(),
    $result->usedPreviousSecret,
    $context->ip,
    $result->record->organisationId(),
));
```

Pest helpers (`assertTokenAbsentFrom`, `assertInvalidToken`, `assertInsufficientScope`,
`assertIpNotAllowed`, `assertLegacyTokenUsed`) ship under `Qiick\ApiKeys\Testing\` via
**autoload-dev** only. Consumer apps should `require` `vendor/qiick/laravel-api-keys/src/Testing/functions.php`
from their `Pest.php` (do not put them on production `autoload.files`).

## Public API and deprecation policy

The frozen public surface (classes, config keys, env names, commands, events and
wire formats) is listed in [docs/public-api.md](./docs/public-api.md); anything
else in `src/` is `@internal`. This package follows
[Semantic Versioning](https://semver.org/spec/v2.0.0.html):

- **Deprecation in minor releases:** a deprecated public API (class, method,
  interface, config key or environment variable) is marked `@deprecated` with
  its replacement, recorded under "Deprecated" in `CHANGELOG.md` and in
  `UPGRADING.md`, and keeps working for at least one minor release. A renamed
  config key or env name is still read as a fallback until removal.
- **Removal in major releases only:** nothing deprecated is removed within the
  same major version; removals happen at the next major (`2.0.0`).
- **Pre-1.0:** in `0.x`, breaking changes are recorded in `UPGRADING.md` before
  each tagged release. From `1.0.0` the public API above is frozen.

## Development

```bash
composer update
composer test      # Pest
composer lint      # Pint
composer analyse   # PHPStan level max
```


No `composer.lock` is committed (library). CI resolves with `--prefer-lowest` and stable
across PHP 8.4/8.5 × Laravel 12/13. See the [dependency register](./docs/dependencies.md).

## Security

See the [security checklist](./docs/security-checklist.md) for the tests behind
these guarantees and [SECURITY.md](./SECURITY.md) for private reporting.

## License

MIT. See [LICENSE](./LICENSE).
