# Public API

Everything listed here is the public API frozen at 1.0: it changes only as the
deprecation policy in the README allows. Everything else in `src/` is marked
`@internal` and may change in any release. `tests/Arch/PublicApiTest.php` fails
when a class is neither `@api` nor `@internal`, or when an `@api` class is
missing from this page.

## Deprecation policy

See the [README policy](../README.md#public-api-and-deprecation-policy) for the
minimum deprecation window, replacement notices and the major-release boundary.

## Classes, interfaces and enums

Public means the class name, its public methods and constructor, its public
constants and readonly properties, and for enums the case names and backing
values (backing values are wire or storage values). A public method marked
`@internal` is not part of it: `ApiKeysServiceProvider::nestedDefaults()`,
`validateConfiguration()`, `wholeNumberSetting()`, `booleanSetting()` and
`configuredExpiryRecipients()` are public only for the package's own commands.
Internal on purpose: `RequestRestrictionsService`, `AppEnvironmentService`,
`RandomBytesService`, `PublicSuffixListService` and `EnsuresTestingEnvironmentTrait`.
`ApiKeyUsageService` and `TokenMatchEnum` stay public because public signatures use them
(`ApiKeyAuthenticationService::__construct()` and `TokenCodecService::match()`).

### `Qiick\ApiKeys`

- `ApiKeyAuthenticationService` (class)
- `ApiKeyAuditService` (class)
- `AuthenticationResultData` (class)
- `AuthorizationDecisionData` (class)
- `CacheAttemptLimiterService` (class)
- `CacheLegacyFormatWarningGateService` (class)
- `ConfigLifetimePolicy` (class)
- `ExpiryNoticeClaimSqlService` (class)
- `FailedAttemptLimiterService` (class)
- `GeneratedTokenData` (class)
- `IpAllowlistService` (class)
- `KeyContextData` (class)
- `KeyRestrictionsData` (class)
- `LifetimeAssertionService` (class)
- `ParsedTokenData` (class)
- `RateLimitDecisionData` (class)
- `RequestRestrictionsData` (class)
- `ResourceRestrictionData` (class)
- `ResourceRestrictionsData` (class)
- `RotationData` (class)
- `RotationService` (class)
- `ScopeData` (class)
- `ScopeSetData` (class)
- `SystemClockService` (class)
- `TokenCodecService` (class)
- `ApiKeyUsageService` (class)

### `Qiick\ApiKeys\Console\Commands`

- `CheckApiKeysCommand` (class)
- `NotifyExpiringApiKeysCommand` (class)
- `PruneExpiredQuotasCommand` (class)

### `Qiick\ApiKeys\Contracts`

- `ApiKeyErasureRepositoryContract` (interface)
- `ApiKeyExportRepositoryContract` (interface)
- `ApiKeyLinkedTextErasureRepositoryContract` (interface)
- `ApiKeyRecordContract` (interface)
- `ApiKeyRepositoryContract` (interface)
- `AttemptLimiterContract` (interface)
- `ClockContract` (interface)
- `CompromisedKeyRevokerContract` (interface)
- `EnvironmentResolverContract` (interface)
- `ExpiryRecipientResolverContract` (interface)
- `KeyAuthorizerContract` (interface)
- `LegacyFormatWarningGateContract` (interface)
- `LegacyTokenMatcherContract` (interface)
- `LifetimePolicyContract` (interface)
- `RandomSourceContract` (interface)
- `ScopeVocabularyContract` (interface)
- `UsageSideEffectContract` (interface)

### `Qiick\ApiKeys\Enums`

- `ApiKeyRevocationReasonEnum` (enum)
- `CredentialKindEnum` (enum)
- `ExpiryRecipientEnum` (enum)
- `KeyRejectionCodeEnum` (enum)
- `TokenEnvironmentEnum` (enum)
- `TokenMatchEnum` (enum)

### `Qiick\ApiKeys\Erasure`

- `ApiKeysEraser` (class)
- `ErasureReport` (class)
- `OrganisationScopeUnsupportedException` (class)

### `Qiick\ApiKeys\Export`

- `ApiKeysExporter` (class)

### `Qiick\ApiKeys\Events`

- `ApiKeyAuthenticatedEvent` (class)
- `ApiKeyExpiryNoticeSentEvent` (class)
- `ApiKeyExposedEvent` (class)
- `ApiKeyLegacyFormatWarningSentEvent` (class)
- `ApiKeyLegacyTokenUsedEvent` (class)
- `SubjectErasedEvent` (class)

### `Qiick\ApiKeys\Exceptions`

- `ApiKeyRejectionException` (class)

### `Qiick\ApiKeys\Http`

- `BearerTokenService` (class)
- `ClientIpService` (class)
- `KeyContextService` (class)

### `Qiick\ApiKeys\Laravel`

- `ApiKeysServiceProvider` (class)

### `Qiick\ApiKeys\Notifications`

- `ApiKeyExpiringNotification` (class)
- `ApiKeyLegacyFormatWarningNotification` (class)

### `Qiick\ApiKeys\Testing`

- `ArrayScopeVocabulary` (class)
- `CredentialCeilingConformanceService` (class)
- `DummyMatchProbe` (class)
- `FakeApiKeyRepository` (class)
- `FakeAttemptLimiter` (class)
- `FakeExpiryRecipientResolver` (class)
- `FakeKeyAuthorizer` (class)
- `FakeLegacyFormatWarningGate` (class)
- `FixedClock` (class)
- `FixedEnvironment` (class)
- `FixedRandomSource` (class)
- `InMemoryApiKeyRecord` (class)
### Testing functions (`Qiick\ApiKeys\Testing`, autoload-dev)

- `assertTokenAbsentFrom()`
- `assertInvalidToken()`
- `assertInsufficientScope()`
- `assertIpNotAllowed()`
- `assertLegacyTokenUsed()`

## Interface evolution

Every interface above (`Contracts\*`) can be
implemented by the app: the product implements the record, repository,
authorizer, revoker, recipient resolver, matcher, vocabulary, usage side
effect, erasure and export adapters, and may rebind the clock, environment,
random source, lifetime policy, attempt limiter and warning gate that the
package ships defaults for. Adding a method, or a parameter (even an optional
one), to any of them breaks every implementer, so it is a **breaking change**.
After 1.0 those changes wait for a major release. A new capability ships as a new, optional
interface that the package detects with `instanceof`; the existing interface
stays unchanged. Removing a method or narrowing a return type is breaking for
the same reason.

For Access-backed keys, the [credential perimeter contract](reference-schema.md#credential-perimeter)
defines the verified context, stored binding, mandatory authorizer decision
and protected query.

## Credential ceiling contract (1.0)

The two `KeyAuthorizerContract` ceiling methods are the 1.0 contract: they change only in a major release.

- `authorizeCredentialCeiling(ApiKeyRecordContract $record, ScopeSetData $granted, ?ScopeData $required, KeyContextData $context): AuthorizationDecisionData` — applies the live Access perimeter for a bound credential on every call, intersecting actor, required owner and credential grants within the exact boundary, and denies missing or invalid inputs. Never cache issuance-time ceilings.
- `scopesCreatorMayGrant(ApiKeyRecordContract $record, array $knownScopes, KeyContextData $context): array` — returns every atom the principal may still hold, including implied reads when the owner retains write. The package does not empty the set itself.

Credential ceilings require laravel-access principals: both methods evaluate against live Access grants on the bound credential's `ceiling_principal_id` (`principals.id`, FK with `restrictOnDelete`). Products without laravel-access installed and migrated cannot adopt the live perimeter key.

Deny on missing input: `authorizeCredentialCeiling` denies whenever a required input cannot be resolved or the constraint enforced, and `scopesCreatorMayGrant` returns only what the principal verifiably holds. A request-level decision authorizes rows only through the same Access constraint on the protected SQL query — it never authorizes individual returned rows.

## Personal data export and erasure

`Erasure\ApiKeysEraser::erase()` and `Export\ApiKeysExporter::export()` take
the same subject arguments and cover the same stores: `api_keys` and
`cache:<store>` for the attempt store and the default store. The export
returns `store => {basis: "provided"|"observed", rows: [...]}` with JSON
scalars only. A row may carry its own `basis`, which overrides the store's;
a mixed store takes `observed`, the conservative floor (fleet F37).
Pass a lowercase organisation UUID to scope either operation to that row
boundary. Pass null for a full subject operation.

API key erasure selects rows by ownership, trusted key UUIDs, creator or
revoker references. Pass verified email addresses and system-recorded IP
addresses in `$identifiers`. The package validates its entries as non-empty
strings and provides them to adapters implementing
`ApiKeyLinkedTextErasureRepositoryContract`. The adapter uses them with trusted
public UUIDs for whole-token redaction within linked rows. Existing adapters
receive an empty list. See the [adapter responsibilities](reference-schema.md#personal-data-export-and-erasure).

- `api_keys` (`observed`, rows override): for each credential the subject
  owns now, a `provided` row (what the person set: `name`, `description`,
  `scopes`, `ip_allowlist`, `restrictions`, the three rate limits,
  `metadata`, `expires_at`) and an `observed` row (what the package
  recorded: prefix, versions, kind, owner, organisation, ceiling, usage,
  exposure, rotation and revocation fields, `created_at`, `updated_at`).
  Both carry `is_owner`,
  `is_creator`, `is_revoker` and `public_id`. `id`, `key_hash`,
  `previous_key_hash`, `created_by`, `revoked_by` and the expiry claim
  columns never leave. A key another principal owns now, which the subject
  created or revoked, is one `observed` reference row: the three flags,
  `public_id`, `credential_kind`, `created_at` and `revoked_at`, never that
  key's values. Timestamps are RFC 3339 UTC strings; JSON columns stay JSON
  strings.
- `cache:<store>` (`observed`): always empty. Attempt counters and
  legacy-format warning markers are short-lived operational data, excluded
  from the export: they expire on their own, the eraser still removes them,
  and the exporter never touches the cache (a read can expire or delete an
  entry). The stores are listed so the export's store names stay the
  eraser's.

## Config keys

Every key sits under `api-keys.` in `config/api-keys.php`; the published file
documents each one.

- `product_prefix`
- `environment`
- `token_version`
- `hash_algorithm`
- `rotation_grace_hours`
- `rotation_max_grace_hours`
- `usage_throttle_seconds`
- `usage_bypass_throttle_on_ip_change`
- `default_rate_limit_per_minute`
- `failed_attempts_per_minute`
- `resource_metadata_url`
- `cache_store`
- `quotas.schedule`
- `max_lifetime_days`
- `expiry.notice_days`
- `expiry.claim_lease_seconds`
- `expiry.recipients`
- `expiry.notification`
- `legacy_matchers`
- `legacy.accept_until`
- `legacy.warn_days_before`
- `legacy.warning_notification`

`failed_attempts_per_minute` accepts 1–600 failed attempts per address bucket
per minute and defaults to 20. Missing or invalid client addresses share a
single fallback bucket at this same limit. `default_rate_limit_per_minute` accepts 1–6,000 requests
per key per minute and defaults to 60. The package validates the configured
values and their environment variables at boot and in `api-keys:check`.
Direct construction of `FailedAttemptLimiterService` also requires a per-IP
limit in 1–600 and throws `InvalidArgumentException` outside that range.

`expiry.notice_days` and `legacy.warn_days_before` accept 0–36,500 days,
`expiry.claim_lease_seconds` accepts 1–86,400 seconds, and
`rotation_max_grace_hours` accepts 0–8,760 hours. `rotation_grace_hours` must
not exceed `rotation_max_grace_hours`. The app fails at boot outside these ranges.

`usage_bypass_throttle_on_ip_change` is infrastructure tuning for writes of
`last_used_*` after successful authentication. It defaults to `true` so
the first use from a changed, known client IP is recorded immediately. Set
`API_KEYS_USAGE_BYPASS_ON_IP_CHANGE=false` to keep these writes on the
`usage_throttle_seconds` interval and accept a lag in the usage metadata.
First use is recorded with either value. The optional `UsageSideEffectContract`
runs after a successful usage write. Its `$wasFirstUse` is true for one
request, also when several requests race on a new key: the bound
`AttemptLimiterContract` counts them. Authentication, IP restrictions,
authorization and rate limits are evaluated independently of this setting.

The package also reads `app.timezone` (`api-keys:check` requires UTC) and the
default cache store (`cache.default`) when `cache_store` is null, for the bound
`AttemptLimiterContract` and the legacy-format warning gate (see
[the store requirements](security.md)). `api-keys:check` warns when
`cache:clear` would empty that store.

## Environment variables

- `API_KEYS_CACHE_STORE`
- `API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE`
- `API_KEYS_ENVIRONMENT`
- `API_KEYS_EXPIRY_CLAIM_LEASE_SECONDS`
- `API_KEYS_EXPIRY_NOTICE_DAYS`
- `API_KEYS_FAILED_ATTEMPTS_PER_MINUTE`
- `API_KEYS_HASH_ALGORITHM`
- `API_KEYS_LEGACY_ACCEPT_UNTIL`
- `API_KEYS_LEGACY_WARN_DAYS_BEFORE`
- `API_KEYS_MAX_LIFETIME_DAYS`
- `API_KEYS_PRODUCT_PREFIX`
- `API_KEYS_RESOURCE_METADATA_URL`
- `API_KEYS_ROTATION_GRACE_HOURS`
- `API_KEYS_ROTATION_MAX_GRACE_HOURS`
- `API_KEYS_TOKEN_VERSION`
- `API_KEYS_USAGE_BYPASS_ON_IP_CHANGE`
- `API_KEYS_USAGE_THROTTLE_SECONDS`
- `QIICK_API_KEYS_ALLOW_FAKES` (tests only: lets the `Testing` doubles run outside `testing`)

## Artisan commands

- `api-keys:notify-expiring`
- `api-keys:check`
- `api-keys:prune-quotas` (`--dry-run`), scheduled hourly by the package unless `quotas.schedule` is false

## Publish tags

- `api-keys-config`

## Migrations

Products own the `api_keys` table. Copy the
[create-table stub](../database/stubs/create_api_keys_table.php.stub) into the
product and follow the [reference schema](reference-schema.md).
Persist `token_version` and `hash_algorithm` from the codec with each digest.
`api-keys:check` rejects a database default on either column.
`ExpiryNoticeClaimSqlService` supplies the claim statements and accepts the
actual table name (including the connection prefix) and the public ID column.

## Translations

Products may define these keys; each refusal falls back to an English message:
`api_keys.invalid_token`, `api_keys.insufficient_scope`, `api_keys.ip_not_allowed`,
`api_keys.no_usable_scopes`, `api_keys.too_many_requests`, `api_keys.service_unavailable`,
`api_keys.request_not_allowed`.

## Wire and storage formats

- Token shape `{product}_{live|test}_{id}{secret}[checksum]` and the scanner
  regex in the README; `token_version` 0 (legacy), 1, 2.
- Refusal `error` codes: `KeyRejectionCodeEnum` backing values; RFC 6750
  `WWW-Authenticate` on `invalid_token` and `insufficient_scope`; `Retry-After`
  and `X-RateLimit-*` on `too_many_requests` (`X-RateLimit-Reset` in seconds
  until the reset, not an epoch timestamp); `503 service_unavailable` when the
  attempt store is down.
- `ApiKeyRejectionException::missingToken()` returns `401` with the `invalid_token` JSON
  body and `WWW-Authenticate: Bearer realm="api-keys"`, plus `resource_metadata`
  when configured.
- The authenticator filters candidates by the trusted client IP before checking
  secrets, rotation grace or credential state. When no candidate remains,
  an IP denial follows the same `401 invalid_token` result and configured
  failed-attempt accounting as a lookup miss. An exhausted bucket returns `429`.
  The `invalid_token` Bearer challenge follows
  [RFC 6750 §3.1](https://www.rfc-editor.org/rfc/rfc6750.html#section-3.1).
- The `403 ip_not_allowed` factory, its enum case, translation key and
  `assertIpNotAllowed()` helper are frozen for product-owned refusal paths.
  API key authentication uses the generic `401 invalid_token` path for IP
  denials.
- Stored digests use `$algorithm$v=1$<lowercase hex>`. The verifier also reads
  bare 64-hex SHA-256. It refuses unknown tags, and the algorithm in the
  current digest must match the row's `hash_algorithm`.
  `TokenCodecService::lookupDigests()` returns all the supported lookup
  values for a product query by digest. Support for new algorithms or
  digest tags can be added in a minor release.
- Stored values: `CredentialKindEnum`, `ApiKeyRevocationReasonEnum`, `TokenEnvironmentEnum` and
  `ExpiryRecipientEnum` backing values; the `restrictions` JSON shape version 1
  (`KeyRestrictionsData::VERSION`).
- Activity property `api_key_id` (`ApiKeyAuditService::withApiKeyId`).

## Events

The package dispatches `ApiKeyExpiryNoticeSentEvent`,
`ApiKeyLegacyFormatWarningSentEvent` and `SubjectErasedEvent`.
Products dispatch `ApiKeyAuthenticatedEvent`, `ApiKeyExposedEvent` and
`ApiKeyLegacyTokenUsedEvent`.

Key events are readonly and carry the key's public UUID and its organisation
UUID when scoped. Every key event constructor requires `organisationId`.
Pass an explicit null for installation scope. The erasure event carries
aggregate counts. Custom expiry and legacy-warning notification constructors
receive the key's public UUID and a UTC deadline. Default notices resolve the
record at render time through `ApiKeyRepositoryContract::findByPublicId()`.
Keep queued payloads limited to identifiers and the metadata needed to render
or handle the event.
