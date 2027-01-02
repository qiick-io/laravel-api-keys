# Upgrading

## 1.0.0-rc.13

From `1.0.0-rc.12`, run `composer update qiick/laravel-api-keys`. There are no
schema or contract signature changes. The bundled Public Suffix List snapshot is
unchanged. This release keeps secrets out of diagnostics; check each behaviour
change below before you deploy.

**Native serialization is refused.** `serialize()` and `unserialize()` now throw
`LogicException` for `AuthenticationResultData`, `InMemoryApiKeyRecord` and
`FakeApiKeyRepository`. Code that queued, cached or stored one of these objects
fails at the call to `serialize()`. Pass a public key ID to queued jobs or caches
and load the record where needed. The token DTOs keep their redacted
serialization, as before: `GeneratedTokenData`, `ParsedTokenData` and
`RotationData` serialize with secrets, digests and plaintext replaced by
`[REDACTED]`, and still refuse `unserialize()`.

**JSON shapes change.** `json_encode()` now returns:

- for `AuthenticationResultData`:
  `{"grantedScopes": …, "usedPreviousSecret": …, "legacyMatcherClass": …}`.
  The host record is omitted, so a model's attributes no longer appear in the
  JSON of an authentication result.
- for `FakeApiKeyRepository`: `{"casVersions": {…}, "now": …}`. The public
  history arrays `recordedUsages`, `expiryNotifications` and `claimTokensUsed`
  are omitted. Tests that asserted on the old JSON read those properties
  directly instead.

`InMemoryApiKeyRecord` keeps its digests private, so its JSON is unchanged. The
PHP properties and named constructor arguments of all these classes stay
available.

**Debug output is redacted.** `var_dump()` and `print_r()` show only
`grantedScopes`, `usedPreviousSecret` and `legacyMatcherClass` for an
authentication result, `publicId` and `keyPrefix` for `InMemoryApiKeyRecord`,
and `casVersions` and `now` for `FakeApiKeyRepository`. The service provider
registers Symfony VarDumper casters for these three classes and for
`GeneratedTokenData`, `ParsedTokenData` and `RotationData`. They apply to
Laravel's `dump()` and `dd()` and to every default cloner created after package
registration. Stack traces redact the host record in the authentication and
rotation parameters.

**Documented boundaries.** These paths still read credential state; handle them
in the product (see the [security guide](docs/security.md#deployment-checklist)):

- `var_export()`, array casts and reflection can read the published token and
  digest fields, the authentication result's host record and the fake
  repository's public history arrays. In log context, use public key IDs or an
  explicit safe projection.
- A Symfony cloner built with an explicit replacement caster list uses the
  caller's configuration, without the package casters.
- Host adapters own query logging and exception reporting for the expiry-notice
  claim bindings. Omit those bindings from SQL logs and query exception reports,
  and log the public key ID.

## 1.0.0-rc.12

From `1.0.0-rc.11`, run `composer update qiick/laravel-api-keys`. There are no
schema or contract signature changes.

- **`ApiKeyRevocationReasonEnum` gains `signed_out_everywhere`,
  `two_factor_reset`, `two_factor_disabled`, `sessions_revoked` and
  `admin_grant`.** An exhaustive `match` over the enum needs arms (or a
  default) for the five new cases.

## 1.0.0-rc.11

From `1.0.0-rc.10`, run `composer update qiick/laravel-api-keys`. There are no
schema or contract signature changes. The bundled Public Suffix List snapshot is
unchanged. Three security fixes change behaviour; check each before you deploy.

**Exposed keys stop authenticating when `exposed_at` is set.** The key is refused
as `401 invalid_token`, also for a secret still in rotation grace, before
revocation completes. `RotationService::rotate()` now uses zero grace for an
exposed key, whatever grace you pass. To keep the credential, rotate it while the
marker is still set and clear `exposed_at` in the same write as the new digest
and the three null grace fields. Otherwise issue a replacement key. Keep the
exposure history in your audit log.

**Export rows with a null `owner_principal_id` are no longer owned.**
`ApiKeysExporter` treats a row as owned only when `owner_principal_id` matches
one of the subject's IDs; a null value makes it an attributed reference at most.
Principal-based adapters must include the stored column, including null.
Adapters with a direct owner column verify ownership themselves and omit
`owner_principal_id`, as before. See the
[export contract](docs/reference-schema.md#export-gdpr-art-15--20).

**Missing or invalid client addresses share one failed-attempt bucket.** Until
now the limit was skipped for them. They now count against one shared bucket at
`failed_attempts_per_minute` and receive `429` while it is full. Configure
Laravel's trusted proxies so `ClientIpService::from()` returns the client address,
or every client behind a misconfigured proxy shares that bucket.

## 1.0.0-rc.10

From `1.0.0-rc.9`, run `composer update qiick/laravel-api-keys`. There are no
schema or export changes. The bundled Public Suffix List snapshot is unchanged.
The erasure contract changes, so complete the steps below before you run an
erasure with this release.

**Update the orchestrator.** Pass only the account's verified email addresses and
the IP addresses your system recorded in the `$identifiers` argument of
`ApiKeysEraser::erase()`. Remove usernames, display names and unverified email
addresses from that list.

**Update the erasure adapter** if you copied or followed the earlier reference
adapter, contract or reference schema:

1. Select rows only by ownership, trusted key UUIDs and matching `created_by` or
   `revoked_by` references. Remove the scan for rows with matching text, and the
   text and metadata rules that use names, usernames or substring matches.
2. On another owner's key, clear the matching creator and revoker references. Clear
   the revocation note together with a matching `revoked_by`.
3. Apply the requested organisation filter to every query.
4. Within the selected rows, redact only whole, case-insensitive matches of the
   verified email addresses, the recorded IP addresses and the trusted public UUIDs.
5. Implement `ApiKeyLinkedTextErasureRepositoryContract` instead of
   `ApiKeyErasureRepositoryContract` once the adapter follows these rules. The
   method signatures are the same.

Until an adapter implements the new contract, `ApiKeysEraser` passes it an empty
`$identifiers` list, so it redacts no email or IP address from text. See the
[updated reference schema](docs/reference-schema.md#personal-data-export-and-erasure).

The default notice mails now label the key's name `Key name (free text)` and cut
it at 80 characters. Update any test that matches the old `Name:` line.

## 1.0.0-rc.9

From `1.0.0-rc.8`, run `composer update qiick/laravel-api-keys`. There are no
schema, export or contract changes. The bundled Public Suffix List snapshot is
unchanged.

**Quota windows start again once.** The counters of each key are now named after
its public ID instead of its internal ID, so a key never inherits the quota of an
earlier key after a database restore or `migrate:fresh`. The first requests after
the upgrade open new minute, day and month windows. While old and new workers run
together, each version counts on its own, so deploy to all workers together.

The old counters expire on their own, at most 30 days after the upgrade.
`ApiKeysEraser` still deletes them. It also deletes counters left in the default
cache store from before you set `API_KEYS_CACHE_STORE`, so an erasure report can
count more `cache:<store>` entries than before.

If your `KeyAuthorizerContract::rateLimit()` returns its own bucket keys, name
them after `publicId()` too.

**Run Laravel's scheduler if the quotas are in a database store.** The package now
schedules `api-keys:prune-quotas` hourly on one server. It deletes the expired
quota and failed-attempt rows, which otherwise stay in the table. The first run
deletes every row that has expired so far;
`php artisan api-keys:prune-quotas --dry-run` counts them first. If the quotas
share the application's cache table, its expired rows go too. To schedule the
command yourself, set `quotas.schedule` to `false` in `config/api-keys.php`. A
config published earlier needs no change: it uses the default, `true`. Other
stores need nothing, because the command does nothing there.

- `config:clear`, `config:cache`, `optimize:clear` and `optimize` run when the
  cached config holds a value that this release refuses, so you no longer delete
  `bootstrap/cache/config.php` by hand. `config:cache` still refuses to store
  such a value.
- `api-keys:check` no longer fails because `CACHE_STORE` is `null` when the quotas
  have their own store. It prints a warning when the default store cannot be built.
- Throttle your API routes in the product as well. A request with a valid key that
  the package refuses counts towards neither the key's quota nor the
  failed-attempt limit ([deployment checklist](docs/security.md#deployment-checklist)).

## 1.0.0-rc.8

From `1.0.0-rc.7`, run `composer update qiick/laravel-api-keys`. There are no
schema, export or contract changes. The Public Suffix List snapshot is unchanged.

**Check the rotation grace before you deploy.** The app now fails at boot when
`API_KEYS_ROTATION_GRACE_HOURS` (24 by default) is above
`API_KEYS_ROTATION_MAX_GRACE_HOURS`. If you set the maximum to 0 to disable the
grace, set `API_KEYS_ROTATION_GRACE_HOURS=0` too. These settings also have an
upper limit now, and a larger value fails at boot:

| Setting | Maximum |
| --- | --- |
| `expiry.notice_days`, `legacy.warn_days_before` | 36,500 |
| `rotation_grace_hours`, `rotation_max_grace_hours` | 8,760 |
| `expiry.claim_lease_seconds` | 86,400 |

If a config cache built before the upgrade holds a refused value, 1.0.0-rc.8 also
refuses `config:clear` and `optimize:clear`. Delete `bootstrap/cache/config.php`,
correct the value and run `php artisan config:cache`. Later releases let
`config:clear`, `config:cache`, `optimize:clear` and `optimize` run in that state.

**Expiries must be in the future.** `RotationService::rotate()` and
`LifetimeAssertionService::assertAllows()` throw an `InvalidArgumentException`
for an expiry that has already passed.

**Give the quotas their own cache store.** `php artisan cache:clear` and
`optimize:clear` empty the default cache store. If the quotas live there, each run
gives every key a fresh day and month quota, lifts failed-attempt lockouts and
repeats the legacy-format warnings. `api-keys:check` now warns about this. It
still exits 0, so the deploy continues.

To add a dedicated store on the database:

1. Create its table in a product migration:

   ```php
   Schema::create('api_key_cache', function (Blueprint $table): void {
       $table->string('key')->primary();
       $table->mediumText('value');
       $table->bigInteger('expiration')->index();
   });
   ```

2. Add the store to `stores` in `config/cache.php`:

   ```php
   'api_keys' => [
       'driver' => 'database',
       'connection' => env('DB_CACHE_CONNECTION'),
       'table' => 'api_key_cache',
   ],
   ```

   The connection also needs Laravel's `cache_locks` table.
3. Set `API_KEYS_CACHE_STORE=api_keys`, deploy to all workers together and run
   `php artisan api-keys:check`. The warning is gone.

With Redis, add a connection with its own `database` number in
`config/database.php` and a cache store that uses it. A different prefix is not
enough, because clearing a Redis store empties its whole database.

Later releases delete the expired rows of this table with
`api-keys:prune-quotas`, which the package schedules hourly. Laravel's scheduler
must run. On this release, delete rows whose `expiration` has passed yourself.

Changing the store restarts the current quota windows once. A legacy-format
warning that was already sent can be sent once more, because its record moves
from the default store to `API_KEYS_CACHE_STORE`.

- `UsageSideEffectContract::afterRecorded()` receives `wasFirstUse = true` once
  per key, also when several first requests arrive together.
- `api-keys:notify-expiring` continues with the other keys when a database error
  stops one notice. It prints `recording_failed`, `release_failed` or
  `listener_failed` for that key.

## 1.0.0-rc.7

From `1.0.0-rc.6`, run `composer update qiick/laravel-api-keys`. There are no
schema, export or contract changes. The Public Suffix List snapshot is unchanged.

This release fixes [GHSA-q7j7-787f-6jrg](https://github.com/qiick-io/laravel-api-keys/security/advisories/GHSA-q7j7-787f-6jrg).

**Review stored IP allowlists before you upgrade.** An IPv4-mapped entry with
prefix `/96`, such as `::ffff:0:0/96`, used to match every IPv4 client. It is
now invalid, and an allowlist that holds one denies its key from every address.
List the keys to correct with the installed version, for example in
`php artisan tinker`:

```php
$ips = new Qiick\ApiKeys\IpAllowlistService;

App\Models\ApiKey::query()->whereNotNull('ip_allowlist')->get()
    ->filter(fn ($key) => collect($key->ip_allowlist)->contains(
        fn ($entry) => is_string($entry) && str_ends_with($entry, '/96') && str_contains($entry, ':')
            && strlen((string) $ips->packed(substr($entry, 0, -3))) === 4,
    ))
    ->pluck('ip_allowlist', 'key_prefix');
```

Replace each entry with the IPv4 addresses or ranges the key needs. Write
`0.0.0.0/0` only if every IPv4 address must be allowed. Mapped prefixes longer
than `/96` still work.

- `api-keys:notify-expiring` exits 1 when expiry notices or legacy-format
  warnings were due and every one of them failed. If you use the default
  notifications, create Laravel's `notifications` table
  (`php artisan make:notifications-table`, then `php artisan migrate`).
- `api-keys:check` warns when quotas are counted on a file SQLite database
  without locking settings. Set `transaction_mode` to `IMMEDIATE` and a
  `busy_timeout` on that connection.

## 1.0.0-rc.6

From `1.0.0-rc.5`, run `composer update qiick/laravel-api-keys`. There are no
schema, export or contract changes. The Public Suffix List snapshot is unchanged.

Run `php artisan api-keys:check` before deploying to production. The command
exits 1 for `array` when Laravel's environment is exactly `production`, and
for `null` in any environment. This applies to backing stores at any depth
in a failover chain or behind a memoized store. Set `API_KEYS_CACHE_STORE`
to a shared store such as Redis or the database cache on MySQL or PostgreSQL,
or update the failover targets in `config/cache.php`. If the application
binds its own `CacheAttemptLimiterService`, configure the store on that binding.
The `file` driver still warns and is suitable only for workers sharing a local
filesystem. An in-memory SQLite quota store also warns.

## 1.0.0-rc.5

From `1.0.0-rc.4`, run `composer update qiick/laravel-api-keys`. There are no
schema changes. The Public Suffix List snapshot is unchanged.

- Upgrade all workers sharing the quota store together. The default limiter
  needs Redis, the database cache store, or a cache store that supports shared
  Laravel locks. `php artisan api-keys:check` exits 1 if the configured limiter
  store cannot keep or lock quota windows. Custom stores can provide locks or
  use a custom `AttemptLimiterContract` binding.
- Requests that exceed a quota receive HTTP 429 with `Retry-After` set to the
  time remaining in the quota window.

- Review stored origin wildcards over domains with an active `*.domain` rule
  in the bundled Public Suffix List. The wildcard now fails closed. Use
  concrete origins or a subdomain under your control.
- When renewing through `RotationService`, persist `RotationData::expiresAt`
  and clear the three notice fields when `shouldResetExpiryNotice` is true.
  See the [rotation example](README.md#rotation-product-persistence).
- Validate `legacy_matchers` and `expiry.recipients` as lists. Set
  `max_lifetime_days` between 1 and 36,500 or leave it unset. Rebuild cached
  configuration after correcting settings.

## 1.0.0-rc.4

From `1.0.0-rc.3`, run `composer update qiick/laravel-api-keys`. There are no
schema, export or contract changes.

- The bundled Public Suffix List is refreshed to the 2026-12-21 upstream
  snapshot. It adds 159 plain rules and 11 wildcard rules and removes 17
  plain rules. Stored origin wildcards over newly listed suffixes fail
  closed. Search stored `restrictions` for wildcards over the suffixes named
  in the changelog. Removed suffixes now pass origin wildcard validation.
  See [Every release: Public Suffix List refresh](#every-release-public-suffix-list-refresh).

## 1.0.0-rc.3

From `1.0.0-rc.2`, run `composer update qiick/laravel-api-keys`. There are no
schema, export or contract changes. The Public Suffix List snapshot is unchanged.

- When rebuilding config from an older published file, review environment-backed
  defaults for missing nested keys. Explicit values keep their precedence.
  Rebuild the config cache to pick up environment-backed values for missing keys.
- Custom `ShouldQueue` expiry notices and legacy-format warnings now use one job
  per notice and share the notification's connection, queue, delay and middleware
  across recipients and channels. Verify that workers listen on that queue and
  update monitoring to read the separate `queued` count. A notice counts as sent
  only after delivery. A failed constructor or an exhausted job leaves the notice
  eligible for a later run.

## 1.0.0-rc.2

From `1.0.0-rc.1`, run `composer update qiick/laravel-api-keys`. There are no
config, schema, export or contract changes, so nothing else needs to change.
The Public Suffix List snapshot is unchanged. Read the `1.0.0-rc.1` section
below when moving from a beta.

## 1.0.0-rc.1

- On Laravel 12, upgrade Illuminate to 12.77 or later. Laravel 13 remains supported.
- **Adopter gate.** A product with `API_KEYS_FAILED_ATTEMPTS_PER_MINUTE=0`
  or `API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE=0` will not boot. Before adopting
  the RC, check `.env`, `.env.example`, `phpunit.xml`, CI variables and published
  `config/api-keys.php`. Use a whole number in 1–600 for the failed-attempt
  limit and 1–6,000 for the default quota, or remove the overrides to use the
  defaults of 20 and 60. Run `api-keys:check` before rebuilding the configuration
  cache. If product or test code constructs `FailedAttemptLimiterService`
  directly, pass a per-IP limit in 1–600. Other product-code quotas still use
  the authorizer contract.
- Review [product adoption](#product-adoption-for-10) and the
  [beta schema upgrade](#upgrading-from-a-beta) before deploying.

## 0.3.0-beta.4

Use the [event mapping](#event-names-after-030-beta3) and
[rate-limit response mapping](#rate-limit-responses-after-030-beta3).
Update any missing-credential
challenge assertions as described in [Product adoption for 1.0](#product-adoption-for-10).
See the [beta.4 changelog](CHANGELOG.md#030-beta4---2026-11-27) for release details.

## Upgrading from a beta

Published betas are disposable. Run `php artisan api-keys:check` after migrating.
It reports drift against the [reference schema](docs/reference-schema.md#api_keys)
and exits non-zero. Use `--database=<connection>` when your product stores
`api_keys` on a separate connection.

1. Verify the target is the product's beta database. Stop API-key issuance,
   authentication and background writers. Take a database backup.
2. Update the product migration to match the reference schema. On a disposable
   local database, `php artisan migrate:fresh --seed` deletes every table.
   On a shared beta database, recreate only `api_keys` through the product's
   migration. If the original migration creates several tables, use a
   product migration scoped to `api_keys` so the other tables and their
   migration history stay intact. Check dependent foreign keys and references
   before replacing the table.
3. Recreating the table deletes issued keys and grants, rotation and grace
   state, usage history, expiry notice state, and revocation records. Plan to
   reissue credentials and update clients. If any beta data must be retained,
   test a product-owned data conversion and restore before cutting over.
4. Rerun `php artisan api-keys:check` before resuming traffic.

## Product adoption for 1.0

Use a tagged Packagist version and commit the product lockfile. Remove any
development alias for the package. On products with an unfrozen schema, fold
API key changes into the existing migration that creates `api_keys`, then verify
install from an empty isolated database. For existing data, plan a backfill
and rollback before changing ownership, uniqueness or column types.

### Every product

- Match the [reference schema](docs/reference-schema.md#api_keys) and keep its
  UUID separate from the internal key used for cache buckets. Preserve existing
  token versions and hashes. Write the issuance DTO's token version, hash and
  algorithm. Persist every rotation field under
  a row lock, including the previous prefix, hash and expiry. Treat grant rows
  as `oauth_grant`, with their client UUID, and refuse them on the API-key path.
- **Exposed keys stop authenticating as soon as `exposed_at` is set.** This
  closes the gap before revocation completes and covers secrets still in grace.
  `RotationService::rotate()` always uses zero grace for an exposed key, even
  when the configured grace is longer, so the displaced secret stays unusable
  when the marker is cleared. Issue a replacement key, or rotate an unrevoked
  key while its exposure marker is still set and clear the marker in the same
  write as the new digest and the three null fields returned for the grace slot.
  Keep the exposure history in the product's audit log.
- Implement `ApiKeyRecordContract` and `ApiKeyRepositoryContract` around the product's model.
  Match current and unexpired previous prefixes and return raw stored JSON
  from the three `raw*()` accessors. Keep nullable SQL columns distinct from
  JSON literal nulls. Repair explicit null resource modes by restoring the
  intended rule before deploying the stricter decoder.
- Apply product permissions and resource restrictions in `KeyAuthorizerContract`,
  including the current owner's permissions. Call `LifetimeAssertionService` before
  persisting issuance. Keep write policies, token redaction and the show-once
  secret flow at the product boundary. Pass the configured failed-attempt limiter
  and the trusted client IP to the authenticator. Run `api-keys:check` on deploy.
- Missing Bearer credentials now return `401` with `WWW-Authenticate: Bearer
  realm="api-keys"` and optional `resource_metadata`; the challenge has no
  `error` parameter. JSON still reports `invalid_token`. Keep invalid, revoked
  and expired credential challenges on the `invalid_token` path, and update
  middleware and response tests that used the same challenge for both cases.
- Pass the trusted client IP and let the package render IP allowlist denials as
  `401 invalid_token` with a Bearer error challenge and failed-attempt accounting.
  Update callers that return a separate IP error for these denials and keep
  their failed-attempt limit checks enabled.
- **Missing or invalid client IPs share a failed-attempt bucket.** The configured
  limit applies even when the client address is unavailable. Requests sharing
  that bucket receive `429` while it is full. Verify trusted proxy configuration
  on deployment so the application receives the client address.
- `API_KEYS_USAGE_BYPASS_ON_IP_CHANGE` remains a deployment setting for usage
  write frequency. Leave the default `true` for timely `last_used_ip` updates.
  With `false`, the usage interval applies even when the IP changes. A host
  that constructs the authenticator passes the checked setting to its
  `bypassThrottleOnIpChange` argument.
- Update public event imports, registrations and queue handling using the
  event mapping below.
- When enabling expiry notices, bind the recipient resolver and schedule the
  command. Use a single conditional claim update for the selected expiry, lease,
  unsent notice and non-revoked key. Bind all timestamps as stored in UTC.
- Bind `ApiKeyErasureRepositoryContract` on the product's writer connection.
  Capture owned key UUIDs, their internal cache IDs and the principal ID in
  the encrypted resumable request before principal cleanup. Call `ApiKeysEraser`
  from the fleet erasure orchestrator. Prove delete, anonymise, attribution-only
  cleanup and retry, including cache cleanup after commit and product conformance
  C17. The [erasure contract](docs/reference-schema.md#personal-data-export-and-erasure)
  lists the row fields and compatibility stores the adapter must cover.
- **An export row with a null `owner_principal_id` is unowned.** This prevents
  a historical key association from disclosing the key's current usage data.
  Principal-based adapters include the stored column, including null. Adapters
  using direct ownership verify the current owner and omit the principal column.

### Adopter-specific changes

- **Excubia.** Replace the development alias with the tagged package. Its
  create migration has the reference collations, explicit credential format,
  non-null UTC creation/update columns and restrictive principal foreign keys.
  The repository's atomic expiry claim checks revocation.
- **Signaculum.** Update the beta pin to pick up the generic IP refusal.
  Its create migration has the reference collations and credential format.
  Keep the required expiry. Its repository uses the shared expiry claim SQL.
- **Instituta.** Keep its UUID primary key mapped to `publicId()`. In the
  existing create migration, widen `hash_algorithm` to at least 64 characters
  and remove its default and the `token_version` default. The shared deploy
  check now reports those defaults even on SQLite. Adapt issuance, lookup and
  rotation to the self-describing digest format and adopt the shared IP
  refusal and failed-attempt contract at the HTTP boundary. Preserve the
  principal perimeter and the key's area and path limits in the authorizer.
- **Externa.** Adopt after stable using forward migrations. Add the reference
  fields for versions (`token_version`, `hash_algorithm`), previous prefix,
  credential kind and principal owner. Add description, request restrictions,
  day and month quotas, metadata, the three expiry notice fields, last-used
  user agent, rotation timestamp, exposure fields and revocation attribution
  and notes. Preserve the existing `oauth_client_id` and backfill those rows as
  `oauth_grant`. Check for duplicate current prefixes before making `key_prefix`
  unique, and keep comparisons case-sensitive. Backfill nullable `scopes`
  from the product's existing authorization data before enforcing required
  scopes. Expand `expires_at` and `previous_key_valid_until` to UTC `dateTime`
  storage with a rollback-compatible switch. Preserve `ek_` readers by
  marking those keys token version 0, keeping SHA-256 hashes, binding a legacy
  matcher with an absolute cutoff and persisting the previous prefix during
  rotation grace. Keep the nullable owner and existing role authorization in
  the adapter until their separate transition.

For Excubia and the second adopter, run product CI on the tagged version and
record at least one week of real use, or one product release cycle, before
the stable package release.

## 1.0.0-rc.1 schema and contract changes

The last schema and contract changes before the 1.0 release candidates. The
products that adopted a beta (Excubia, Signaculum, Instituta) have unfrozen
schemas: fold the changes below into the migration that creates `api_keys`
and [recreate the table](#upgrading-from-a-beta). Externa adopts
after stable through forward migrations.

- **Finalise the digest columns.** Widen `hash_algorithm` to at least
  `string(64)` in the create migration and remove the database defaults for
  `token_version` and `hash_algorithm`. Persist both values returned on
  issuance and rotation, and supply both explicitly for imports. Keep storage
  validation open to new tags and deploy readers before configuring a new
  write algorithm.
- **Update expiry adapters.** Add `ApiKeyRecordContract::name()`. Implement
  `expiringUnnotified($from, $until)` with `expires_at > $from` and
  `expires_at <= $until`, using UTC. Pass the configured table prefix and
  `uuid` or `id` to `ExpiryNoticeClaimSqlService` when the product uses those
  aliases. Custom notification classes receive the public UUID and deadline.
  Update queued notification handlers to resolve display data by UUID and
  drain jobs with the former payload shape before deploying.
- **Update event dispatch and quota forms.** Pass the required
  `organisationId` to all key events. Use the record's organisation UUID
  for scoped keys and an explicit null for installation scope. Pass the key
  public UUID on the legacy-authenticated event.
  Event listeners receive readonly payloads. Rename
  `KeyRejectionCodeEnum::RateLimitExceeded` to `TooManyRequests` and validate
  non-null rate-limit fields as positive integers. In product authorizers,
  use null `maxAttempts` for an unlimited bucket. Zero or negative values now
  throw when constructing `RateLimitDecisionData`. Remove any deprecated
  scopes from stored keys or reissue the affected keys before shrinking the
  vocabulary. A stored scope that leaves the vocabulary disables the whole
  scope set.
- **Trim adapter obligations.** The record interface no longer requires
  `ownerKind()`, `attributes()`, `ownerPrincipalIdentifier()`,
  `exposureSource()`, `lastRotatedAt()`, `oauthClientId()`, `metadata()`
  or `revocationNote()`. Keep product-only getters on the concrete adapter.
  `KeyContextData` no longer accepts `attributes`.
- **Organisation and credential ceiling.** Add the indexed nullable
  `organisation_id` and the indexed nullable `ceiling_principal_id` with
  a restricted FK to Laravel Access `principals.id`. Run the Access principal
  migration first. Keep tagged create migrations frozen and add the columns
  forward for those installations. Before activating the perimeter, provision
  explicit approved ceiling profiles and verified boundaries for existing
  keys, or revoke and reissue them. Never treat a null profile as
  owner-equivalent. Preserve both fields through rotation.
- **Update the key adapters.** Implement `ApiKeyRecordContract::organisationId()`,
  `ceilingPrincipalId()` and `KeyAuthorizerContract::authorizeCredentialCeiling()`.
  The authorizer now receives `?Scope $required` as its third argument and
  `KeyContextData $context` as its fourth. Pass the verified boundary to
  `KeyContextData` or `KeyContextService::fromRequest()`. Both require a
  perimeter by default. Installation-only legacy routes outside Access can
  explicitly pass `isPerimeterRequired: false`. Apply the live Access evaluator
  to protected queries, including its local credential witness. Run the
  [product conformance probe](docs/reference-schema.md#product-conformance-probe)
  before cutover. Deploy compatible
  readers before activating ceiling-backed access and roll back only to a
  reader that enforces the binding.
  See [credential perimeter](docs/reference-schema.md#credential-perimeter).
- **Scope export and erasure.** Append the nullable `$organisationId` to
  `exportForUser()`, `eraseForUser()` and `keyIdsFromSnapshot()`. Match the
  row boundary throughout queries and scope the encrypted cache snapshot
  accordingly. Unlink the ceiling from anonymised credentials before the
  Access erasure step. Legacy adapters that cannot scope safely must throw
  `OrganisationScopeUnsupportedException` when a boundary is supplied.
- **Widen `key_hash` and `previous_key_hash` to `string(255)`** (case-exact,
  `key_hash` still unique) **before deploying this version.** New keys and
  rotations now store a self-describing digest, `$sha256$v=1$<hex>` (76
  characters), which does not fit the old `string(64)`: PostgreSQL and strict
  MySQL refuse the write, and non-strict MySQL would truncate it into a key
  that never verifies. Existing bare 64-hex digests keep verifying as legacy
  SHA-256 and need no backfill. Rotation adds a tag if the digest moves into
  the grace slot.
  Code that compared `TokenCodecService::hash()` with a stored value, or wrote
  `hash('sha256', $token)` itself, writes `TokenCodecService::hash()` instead and lets
  `TokenCodecService::match()` compare. Any other stored value (uppercase hex, an
  unknown tag) now fails closed. How a later algorithm moves in without a
  migration: `docs/decisions/2026-12-01-self-describing-key-digests.md`.
  - **Readers before writers.** A reader from before this version refuses a
    tagged digest (`invalid_token`). On a multi-instance rollout, widen the
    columns, then pause or drain key issuance and rotation until every
    instance (web, queue, scheduler) runs this version, then resume. Otherwise
    a key issued or rotated on an upgraded instance fails on an old one.
  - **Rollback.** Roll back to a reader that understands all algorithms in
    active current and grace slots. A reader from before tags can only read
    legacy SHA-256. With issuance and rotation paused, a product can convert
    tagged SHA-256 digests back to bare SHA-256. Credentials using other
    algorithms need reissuance before returning to a SHA-256-only reader.
  - **Product queries by digest.** The package looks keys up by
    `key_prefix` and verifies with `TokenCodecService::match()`; prefer that path. A
    product query of the form `where('key_hash', $codec->hash($token))` misses
    every row written before the upgrade, whose value is bare hex. Use
    `whereIn('key_hash', $codec->lookupDigests($token))` (one indexed query
    over supported forms), then verify the row with `TokenCodecService::match()`.
    Use the same lookup for import deduplication. The unique index rejects
    identical strings, so different formats of the same credential can
    coexist under different prefixes.
- **Rename `uuid` to `public_id`**, the fleet name (F8) for an id that leaves
  the database. `ExpiryNoticeClaimSqlService` now matches `WHERE public_id = ?`; the
  export rows carry `public_id`. An installation retaining `uuid` passes
  `publicIdColumn: 'uuid'` to the claim methods.
- **Rename `revoked_reason` to `revocation_reason`**, the name mcp-oauth uses
  for the same value on the same grant rows.
- **Every date column is `dateTime`**, never MySQL `TIMESTAMP` (2038 limit and
  session time zone conversion): `expiry_notified_at`,
  `expiry_notice_claimed_at`, `last_used_at`, `last_rotated_at`,
  `exposed_at`, `revoked_at`, `created_at` and `updated_at` join
  `expires_at` and `previous_key_valid_until`. Use `$table->dateTime(...)`
  with no database default: Eloquent writes them from the UTC app clock.
  Declare `created_at` and `updated_at` explicitly as non-null
  (`$table->dateTime('created_at'); $table->dateTime('updated_at');`), not
  with `$table->datetimes()`, which makes them nullable.
- **NO PAD binary collation** on MySQL and MariaDB for `key_prefix`,
  `key_hash`, `previous_key_prefix`, `previous_key_hash` and
  `expiry_notice_claim_token`: `utf8mb4_0900_bin` (MySQL) and
  `utf8mb4_nopad_bin` (MariaDB). `utf8mb4_bin` pads trailing spaces.
- **`ApiKeyRevocationReasonEnum` gains `client`, `expired` and `security`**,
  so it is the superset of mcp-oauth's reasons it always claimed to be. A
  `match` over the enum needs arms (or a default) for them.
- **Cache keys carry a version segment**: `api-key:{id}` is now
  `api-keys:v1:key:{id}`, `api-key-failures:` is `api-keys:v1:failures:` and
  `api-keys:legacy-format-warning:` is `api-keys:v1:legacy-format-warning:`.
  Attempt counters restart once at the deploy. The legacy-format warning
  markers are permanent, so retire the beta ones: before deploying, copy
  each `api-keys:legacy-format-warning:{uuid}:{cutoff}` value to
  `api-keys:v1:legacy-format-warning:{uuid}:{cutoff}` on the default cache
  store, then delete the old key (a store without key listing, such as
  Memcached, can skip the copy and accept one repeated warning per key).
  Without the copy, a warning already sent is sent once more. Until 2.0 the
  eraser also covers the old key, so an unretired marker is
  still erased. A product `KeyAuthorizerContract` that builds its own
  buckets from `RateLimitDecisionData::API_KEY_BUCKET_PREFIX` follows
  automatically; one that hard-codes `api-key:` must update it.
- **GDPR export (fleet F37):** `Export\ApiKeysExporter` mirrors
  `ApiKeysEraser`. Bind `Contracts\ApiKeyExportRepositoryContract` (usually
  on the erasure adapter) and call the exporter from the product's export
  orchestrator. See the
  [export contract](docs/reference-schema.md#export-gdpr-art-15--20).
- **Translation key `api_keys.rate_limit_exceeded` is `api_keys.too_many_requests`**,
  named after the error code like every other refusal key. A product that
  overrides the 429 message renames its translation.
- `FakeKeyAuthorizer::withRateLimit()`, deprecated since 0.2, is gone: use
  `withRateLimits([$decision])`.

### Renames from the betas to 1.0

| Beta name | 1.0 name |
| --- | --- |
| column `api_keys.uuid` | column `api_keys.public_id` |
| column `api_keys.revoked_reason` | column `api_keys.revocation_reason` |
| `ApiKeyRecordContract::revokedReason()` | `ApiKeyRecordContract::revocationReason()` |
| `InMemoryApiKeyRecord` argument `revokedReason` (constructor, `withRevocation()`) | `revocationReason` |
| `FakeKeyAuthorizer::withRateLimit($decision)` | `FakeKeyAuthorizer::withRateLimits([$decision])` |
| translation key `api_keys.rate_limit_exceeded` | `api_keys.too_many_requests` (the F11 error code) |
| cache key `api-key:{id}` | `api-keys:v1:key:{id}` |
| cache key `api-key-failures:{tier}:{network}` | `api-keys:v1:failures:{tier}:{network}` |
| cache key `api-keys:legacy-format-warning:{uuid}:{cutoff}` | `api-keys:v1:legacy-format-warning:{uuid}:{cutoff}` |

The role-suffix class renames of the betas are in the table under
[Role suffixes and clearer names](#role-suffixes-and-clearer-names).
The package has no class aliases, old config keys or old environment names to
remove.

## Strict settings and the bound authenticator

- `config/api-keys.php` no longer casts the numbers and switches it reads
  from the environment. A value that is not digits (or not true / false for
  `API_KEYS_USAGE_BYPASS_ON_IP_CHANGE`) now stops the boot with the key and
  variable in the message, where it used to become 0. Check
  `API_KEYS_TOKEN_VERSION`, `API_KEYS_ROTATION_GRACE_HOURS`,
  `API_KEYS_ROTATION_MAX_GRACE_HOURS`, `API_KEYS_USAGE_THROTTLE_SECONDS`,
  `API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE`, `API_KEYS_EXPIRY_NOTICE_DAYS` and
  `API_KEYS_USAGE_BYPASS_ON_IP_CHANGE` before deploying. A published config
  that still casts them does not hide a typo: boot also reads the variable
  itself and fails on the same values (except under `config:cache`, where
  the environment is not loaded; run `api-keys:check` before caching).
  Remove the casts from a published copy anyway. Numbers past PHP_INT_MAX
  and a `token_version` other than 1 or 2 now fail at boot too. Code that
  reads the settings after boot still gets int / bool.
- `app(ApiKeyAuthenticationService::class)` now resolves with the configured usage
  throttle, IP switch and default rate limit, the bound
  `FailedAttemptLimiterService` and, when bound, `UsageSideEffectContract`. The
  container autowires it, so contextual bindings (`when()->needs()`) and
  `makeWith()` overrides apply. A
  product that builds the authenticator itself, or binds its own, is not
  affected; one that relied on the hard-coded defaults while its config said
  otherwise now gets the configured values.
- `ApiKeyRejectionException::setTranslator()` and `setResourceMetadataUrl()`
  now set an override for the current request or job only: Laravel drops it
  when it resets the scope (the next Octane request or queued job). The URL
  then comes from `api-keys.resource_metadata_url` again. Register an
  app-wide translator as a scoped binding in your own provider:
  `$this->app->scoped(ApiKeyRejectionException::TRANSLATOR_BINDING, fn () => $translator);`.
- `api-keys:check` judges the legacy-warning store whenever
  `api-keys:notify-expiring` would send warnings (`legacy.accept_until` set
  and `legacy.warn_days_before` above 0), with or without legacy matchers.
- The expiry and legacy mails show the key's display name as literal text.
- `ExpiryNoticeClaimSqlService::createTableSqlite()`, `createTableMysql()` and
  `createTablePgsql()` are gone: they were test fixtures. Use the
  [reference schema](docs/reference-schema.md#api_keys).
- A failed notice prints `notification_failed (<exception class>)` instead
  of the exception message. Read the message in the application's own
  exception log, if it reports the exception.

## Role suffixes and clearer names

Public types follow the fleet role suffixes, including interfaces in Contracts.
Update class references alongside the contract changes documented above.
There are no aliases: update imports, bindings and type hints with the table
below (a search and replace on the short name is enough), then rebuild the
config, event and route caches.

| Previous class | Current class |
| --- | --- |
| `Contracts\ApiKeyRecord` | `Contracts\ApiKeyRecordContract` |
| `Contracts\ApiKeyRepository` | `Contracts\ApiKeyRepositoryContract` |
| `Contracts\AttemptLimiter` | `Contracts\AttemptLimiterContract` |
| `Contracts\Clock` | `Contracts\ClockContract` |
| `Contracts\CompromisedKeyRevoker` | `Contracts\CompromisedKeyRevokerContract` |
| `Contracts\EnvironmentResolver` | `Contracts\EnvironmentResolverContract` |
| `Contracts\ExpiryRecipientResolver` | `Contracts\ExpiryRecipientResolverContract` |
| `Contracts\KeyAuthorizer` | `Contracts\KeyAuthorizerContract` |
| `Contracts\LegacyFormatWarningGate` | `Contracts\LegacyFormatWarningGateContract` |
| `Contracts\LifetimePolicy` | `Contracts\LifetimePolicyContract` |
| `Contracts\RandomSource` | `Contracts\RandomSourceContract` |
| `Contracts\ScopeVocabulary` | `Contracts\ScopeVocabularyContract` |
| `Contracts\UsageSideEffect` | `Contracts\UsageSideEffectContract` |
| `CredentialKind` | `Enums\CredentialKindEnum` |
| `ExpiryRecipient` | `Enums\ExpiryRecipientEnum` |
| `KeyRejectionCode` | `Enums\KeyRejectionCodeEnum` |
| `RevocationReason` | `Enums\ApiKeyRevocationReasonEnum` |
| `TokenEnvironment` | `Enums\TokenEnvironmentEnum` |
| `TokenMatch` | `Enums\TokenMatchEnum` |
| `Exceptions\ApiKeyRejection` | `Exceptions\ApiKeyRejectionException` |
| `Events\LegacyTokenUsedEvent` | `Events\ApiKeyLegacyTokenUsedEvent` |
| `Audit` | `ApiKeyAuditProperties` |
| `Console\Commands\CheckApiKeysConfigurationCommand` | `Console\Commands\CheckApiKeysCommand` |
| `LegacyTokenMatcher` | `Contracts\LegacyTokenMatcherContract` |
| `ApiKeyAuditProperties` | `ApiKeyAuditService` |
| `ApiKeyAuthenticator` | `ApiKeyAuthenticationService` |
| `AppEnvironmentResolver` | `AppEnvironmentService` |
| `AuthenticationResult` | `AuthenticationResultData` |
| `AuthorizationDecision` | `AuthorizationDecisionData` |
| `Http\BearerTokenExtractor` | `Http\BearerTokenService` |
| `CacheAttemptLimiter` | `CacheAttemptLimiterService` |
| `CacheLegacyFormatWarningGate` | `CacheLegacyFormatWarningGateService` |
| `Http\ClientIp` | `Http\ClientIpService` |
| `ExpiryNoticeClaimSql` | `ExpiryNoticeClaimSqlService` |
| `FailedAttemptLimiter` | `FailedAttemptLimiterService` |
| `GeneratedToken` | `GeneratedTokenData` |
| `IpAllowlist` | `IpAllowlistService` |
| `KeyContext` | `KeyContextData` |
| `Http\KeyContextFactory` | `Http\KeyContextService` |
| `KeyRestrictions` | `KeyRestrictionsData` |
| `LegacyCutoff` | `LegacyCutoffService` |
| `LifetimeAssertion` | `LifetimeAssertionService` |
| `ParsedToken` | `ParsedTokenData` |
| `PublicSuffixList` | `PublicSuffixListService` |
| `RandomBytesSource` | `RandomBytesService` |
| `RateLimitDecision` | `RateLimitDecisionData` |
| `RequestRestrictions` | `RequestRestrictionsData` |
| `RequestRestrictionsEvaluator` | `RequestRestrictionsService` |
| `ResourceRestriction` | `ResourceRestrictionData` |
| `ResourceRestrictions` | `ResourceRestrictionsData` |
| `Rotation` | `RotationData` |
| `Scope` | `ScopeData` |
| `ScopeSet` | `ScopeSetData` |
| `SystemClock` | `SystemClockService` |
| `TokenCodec` | `TokenCodecService` |
| `UsageRecorder` | `ApiKeyUsageService` |

All names are under `Qiick\ApiKeys\`. The Artisan signatures
(`api-keys:check`, `api-keys:notify-expiring`) did not change. Drain queued
jobs that hold an `ApiKeyLegacyTokenUsedEvent` under its previous name, or an
`ApiKeyRejection`, before deploying. `RevocationReason` takes the `ApiKey`
prefix because laravel-mcp-oauth has a revocation-reason enum of its own.

## Event names after 0.3.0-beta.3

Update the imports in `Event::listen()` registrations, listener type hints,
manual dispatchers, and event fakes and assertions. These classes stay in
`Qiick\ApiKeys\Events` and carry the same payloads.

| Previous class | Current class |
| --- | --- |
| `ApiKeyAuthenticated` | `ApiKeyAuthenticatedEvent` |
| `ApiKeyExpiryNoticeSent` | `ApiKeyExpiryNoticeSentEvent` |
| `ApiKeyExposed` | `ApiKeyExposedEvent` |
| `ApiKeyLegacyFormatWarningSent` | `ApiKeyLegacyFormatWarningSentEvent` |
| `LegacyTokenUsed` | `LegacyTokenUsedEvent` |

Drain jobs containing the old event objects before deploying the new classes.
Rebuild Laravel's event cache if the application caches discovered listeners.

## Every release: Public Suffix List refresh

Origin wildcards are checked against a bundled snapshot of the Public Suffix
List (`resources/public_suffix_list.php`); a monthly workflow opens an issue
when the upstream list changed, and a maintainer refreshes it by pull request.
Patterns are re-validated on every request, so a refresh that lists a new
suffix makes stored origin wildcards over it (for example a new hosting
platform's `https://*.platform.example`) parse as denied: those keys stop
authenticating after you upgrade, with no migration. Each CHANGELOG entry says
whether the list changed; before upgrading, search stored `restrictions` for
wildcards over the suffixes it names.

## Rate-limit responses after 0.3.0-beta.3

- Update API clients, product middleware, monitoring rules and response tests
  to read `too_many_requests` in the JSON `error` field of HTTP 429 responses.
  Clients that also call older deployments should accept `rate_limit_exceeded`
  during the rollout. `KeyRejectionCode::RateLimitExceeded` keeps its case name
  and has a new backing value. `Retry-After`, `X-RateLimit-*` and the translation
  key `api_keys.rate_limit_exceeded` stay the same.

## Expiry claims after 0.3.0-beta.3

- Products with a custom `ApiKeyRepository::claimExpiryNotice()` query must
  add `revoked_at IS NULL` to the same atomic update as the other claim guards.
  Using `ExpiryNoticeClaimSql::claim()` picks up the condition automatically.
  Revocation before the claim prevents the send. Once a claim succeeds, the
  send can already be in flight when revocation commits.

## From 0.3.0-beta.2 to 0.3.0-beta.3

- **Contract break, `ApiKeyRepository`:** the expiry-notice claim is bound to
  a token and to the selected expiry.
  - Add `expiry_notice_claim_token` (string(64), nullable) to `api_keys`.
    Pre-1.0 products put it in their `create_api_keys` migration.
  - `claimExpiryNotice($record, $now, $leaseSeconds, string $claimToken): bool`
    also sets the token, and wins only while `expires_at` is still the
    selected expiry, matched within `ExpiryNoticeClaimSql::expiryWindow()`:
    from the start of its second to one second later.
  - `markExpiryNotified($record, $notifiedAt, string $claimToken): bool` and
    `releaseExpiryNotice($record, string $claimToken): void` apply only while
    the row holds that token and `expires_at`. Both clear the token, and the
    mark returns false when the claim was lost.
  - `ExpiryNoticeClaimSql` has the statements and their new bindings.
    `expires_from` and `expires_until` come from
    `ExpiryNoticeClaimSql::expiryWindow($record->expiresAt())`. Bind them like
    the column's other timestamps (same layout; an explicit offset for
    `TIMESTAMPTZ`), or no claim ever matches. `api-keys:notify-expiring` warns
    when it claims none of the notices it tried.
- A JSON literal `null` (the stored text `null`) in `scopes`, `ip_allowlist`
  or `restrictions` now denies the key and is reported. So does `null` in a
  request list field (`methods`, `route_names`, `origins`, `referrers`).
  - SQL NULL keeps its meaning: in `ip_allowlist` or `restrictions` it means
    "none", and in `scopes` it still denies (no usable scopes). An empty
    allowlist `[]` still allows every IP.
  - When repairing rows, restore the intended scopes, and use SQL NULL only for
    an allowlist or restrictions document that is meant to be absent.
  - The distinction only reaches the package through the raw accessor
    (`ApiKeyRecord::rawIpAllowlist()` and its siblings returning
    `getRawOriginal()`): Laravel's `array` cast turns both into PHP `null`
    before the authenticator can check.
- `KeyRestrictions::parse()` denies `[]`, `''` and any document without
  `v` = 1; only SQL NULL (PHP `null`) is unrestricted. Store SQL NULL, not
  `{}` or `[]`, for a key without restrictions, or those keys stop
  authenticating (fail closed).
- A stored `scopes` or `ip_allowlist` that is a JSON object instead of a list
  denies the key and is reported.
- `restrictions` shapes are checked at every depth (docs/reference-schema.md).
  An array cannot tell `{}` from `[]`, so a decoded array with an empty section
  (`['v' => 1, 'request' => []]`) now denies. Pass the stored string
  (`getRawOriginal('restrictions')`) as the contract asks.
- An `ip_allowlist` entry whose prefix has a leading zero (`203.0.113.0/024`,
  `10.0.0.1/00`) is now invalid, and a list holding one denies the key. Write
  prefixes without leading zeros; `IpAllowlistService::isValidEntry()` validates
  form input by the same rules.

## From 0.3.0-beta.1 to 0.3.0-beta.2

- Redis or Memcached is no longer required. Attempts are counted with
  Laravel's `RateLimiter` on `API_KEYS_CACHE_STORE`, or on the default cache
  store when that is unset. Any store works, but only some are atomic across
  workers; docs/security.md has the table.
- **File store:** `api-keys:check` warns. Parallel workers can exceed the
  limits, even on one server.
- **SQLite database store:** set `'transaction_mode' => 'IMMEDIATE'` (PHP 8.4+)
  and a `busy_timeout` on the connection. Otherwise parallel requests answer 503.
- **Null store:** `api-keys:check` fails, because it keeps no counters.
- For production, use Redis, Memcached, DynamoDB, or the database store on
  MySQL or PostgreSQL.
- A window may admit up to just under twice its limit under load (Laravel's
  `put()` reset at window start, at most once per window). Earlier releases
  admitted exactly the limit on Redis and Memcached.
- `ApiKeyRecord::rawScopes()`, `rawIpAllowlist()` and `rawRestrictions()` must
  return the columns as stored, for example
  `return $this->getRawOriginal('ip_allowlist');`, not through the `array`
  cast. The cast turns JSON that does not decode into null, which reads as "no
  restriction". The authenticator now decodes the string, and a corrupted value
  denies the key and is reported. Decoded arrays are still accepted, so nothing
  breaks if you have not switched yet, but the fail-open case stays until you do.
- `ApiKeyRejection::insufficientScope()` and `noUsableScopes()` throw
  `InvalidArgumentException` for a scope that is not a scope atom
  (`Scope::PATTERN`, such as `items:read`). Pass `Scope::value()`, never raw
  user input.
- `SystemClock` now follows Laravel's clock (`Date::now()`). Tests that freeze or
  travel time move the package's expiry, grace and lease checks too. A
  product `Clock` binding still wins.
- Optional: set `API_KEYS_RESOURCE_METADATA_URL` to your RFC 9728
  protected-resource metadata (absolute https) so the `invalid_token` and
  `insufficient_scope` challenges point MCP / OAuth clients to it.

## From 0.2.0 to 0.3.0-beta.1

### Contract breaks

- `AttemptLimiter` (red-team fix, atomic limits): `hit()` must atomically
  increment and return the new count; add `decrement(string $key)` (no-op on
  a missing counter, never below zero); `tooManyAttempts()` is gone. Delete any
  adapter over Laravel's `RateLimiter` (it is not atomic) and use the bound
  `CacheAttemptLimiter`, which needs a Redis or Memcached default cache store.
  `FailedAttemptLimiter` now exposes `isBlocked()` / `countFailure()` instead of `tooManyAttempts()` / `hit()`;
  `RateLimitDecision` refuses `decaySeconds` below 1.
- `LegacyFormatWarningGate`: `claim(string $key, int $leaseSeconds): ?string`
  returns an owner token; `release(string $key, string $ownerToken)` and
  `markSent(string $key, string $ownerToken)`. Only custom gates need
  changes; the default cache gate is updated.
- `new RequestRestrictions(...)` validates its lists and patterns and throws
  `InvalidArgumentException`. Stored `restrictions` rows holding a pattern that
  is now invalid (for example `https://*.com`, `https://*.github.io` or
  `https://*.co.uk`) parse as denied, so those keys stop authenticating after
  the upgrade (fail closed): narrow the pattern to your own domain first.
  `ApiKeyAuthenticator` no longer takes a `requestRestrictionsEvaluator`
  argument.
- The bound attempt limiter needs Redis or Memcached (array in tests): on any
  other default cache store, the first authentication throws. Set
  `CACHE_STORE=redis` (or bind your own `AttemptLimiter`) and add
  `php artisan api-keys:check` to the deploy pipeline, which fails on an
  unsupported store. Boot itself fails when
  `API_KEYS_FAILED_ATTEMPTS_PER_MINUTE`, `API_KEYS_EXPIRY_CLAIM_LEASE_SECONDS`
  or `API_KEYS_LEGACY_WARN_DAYS_BEFORE` is not digits only.
- `api-keys.max_lifetime_days` is now enforced on rotation by default, and a
  value that is not a whole number >= 1 fails at boot. Unset it to keep the
  previous (unenforced) behaviour.

## From 0.1.0 to 0.2.0

### Reference schema

`docs/reference-schema.md` is the normative column list products adopt. Notable
pre-1.0 additions versus the 0.1.0 sketch:

- `key_prefix` is **unique** (`string(32)`); `key_hash` stays unique.
- New columns: `token_version`, `hash_algorithm`, `previous_key_prefix`,
  `credential_kind`, `oauth_client_id`, `description`, `metadata`,
  `restrictions`, `rate_limit_per_day` / `rate_limit_per_month`,
  `last_used_user_agent`, `last_rotated_at`, `expiry_notified_at`,
  `expiry_notice_claimed_at`, `exposed_at` / `exposure_source`,
  `revoked_by` / `revoked_reason` / `revocation_note`.
- No `owner_kind` or `oauth_grant_uuid` column (principal kind; grant id is
  `uuid`).

### Contract breaks

- `ApiKeyRecord`: add `publicId()`, version/hash/credential/restrictions/quota
  and attribution methods (see interface).
- `ApiKeyRepository::recordUsage(..., ?string $userAgent, ...)`; add
  `findByPublicId`, `expiringUnnotified`, `markExpiryNotified`,
  `claimExpiryNotice($record, $now, $leaseSeconds)` /
  `releaseExpiryNotice` (lease CAS before send; mark after success);
  `ApiKeyRecord::expiryNoticeClaimedAt()`; `findCandidatesByPrefix` also
  matches `previous_key_prefix` in grace. Products implement claim via
  {@see \Qiick\ApiKeys\ExpiryNoticeClaimSql} (set
  `expiry_notice_claimed_at` when unsent and unclaimed or lease-expired;
  stamp `expiry_notified_at` only after a successful send). The lease uses
  **app/worker time** (bound `$now` / cutoff), not DB `NOW()`: clock skew
  across workers can reclaim a live claim early. Keep
  `api-keys.expiry.claim_lease_seconds` (default 900) above worst-case
  notification send latency, or an in-flight send can be reclaimed and
  produce a double notice.
- `KeyAuthorizer::scopesCreatorMayGrant(ApiKeyRecord, ...)` (was creator id);
  `rateLimit()` returns `list<RateLimitDecision>`; add `authorizeResources`.
- `UsageSideEffect::afterRecorded` gains `$userAgent`.
- `ApiKeyAuthenticated::$apiKeyId` is `string` (UUID only).
- `TokenCodec::issue()` defaults to token version 2; `match()` takes
  `$hashAlgorithm`.
- `Rotation` gains `previousKeyPrefix`, `lastRotatedAt`, `tokenVersion`.
  Legacy → canonical rotations with grace keep `previous_key_prefix`.
- New denial: `ApiKeyRejection::requestNotAllowed()` → `403 request_not_allowed`.
- Runtime deps: `illuminate/console`, `illuminate/notifications`.
- New Artisan command: `api-keys:notify-expiring` (bind `ExpiryRecipientResolver`).
- Day/month quotas (`rate_limit_per_day` / `rate_limit_per_month`) are windows of
  86_400 / 2_592_000 seconds, not calendar day/month buckets. Durable calendar
  quotas remain LATER. (Since 0.3.0-beta.1 they are counted by
  `CacheAttemptLimiter`, see above.)
- Origin/referrer restriction patterns are structured: exact origin,
  `scheme://*.example.com[:port]` on the host-label boundary, and referrer path
  prefix only after an exact origin. Raw trailing `*` (e.g.
  `https://app.example.com*`) is rejected at parse time.
- `Qiick\ApiKeys\Testing\*` doubles refuse construction unless
  `app()->environment('testing')` or `QIICK_API_KEYS_ALLOW_FAKES=1`.
