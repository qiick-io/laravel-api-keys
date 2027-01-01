# Attempt limits on the product’s cache store

By default, `CacheAttemptLimiterService` counts on `api-keys.cache_store`, using
the Laravel default cache store when the setting is null. An application can
bind the limiter to a different cache repository. `api-keys:check` inspects
the repository the limiter holds, following memoized and failover stores to
their backing stores. The first charge sets the window
expiry. Later charges and refunds preserve that deadline. A full quota bucket
refuses further reservations, and any reservations from earlier buckets in
that request are refunded only while their original windows are live.

A refusal carries `Retry-After` from the bucket that refused the request.
Store failures before a quota decision fail closed as HTTP 503. If an earlier
reservation cannot be refunded after a quota refusal, the limiter reports the
failure and the response remains HTTP 429.

| Store | Coordination |
| --- | --- |
| Redis | A single Lua operation reads and updates the counter and TTL. |
| Database on MySQL or PostgreSQL | A cache row lock serialises bucket updates. Use the writer connection and keep quota accounting outside an application transaction that might roll back. |
| Database on SQLite | Use `transaction_mode => 'IMMEDIATE'` on PHP 8.4+ and a `busy_timeout` for concurrent writes. `api-keys:check` warns if either is missing or the database is `:memory:`. |
| Memcached and DynamoDB | A cache lock serialises changes. Use a shared store and keep store operations within the lock lease. |
| File | Workers must share the same lock filesystem. `api-keys:check` warns. |
| Array | Per-process counters. `api-keys:check` fails when the Laravel environment is exactly `production`, is silent in `testing`, and warns in other environments. |
| Null | Keeps no counters. `api-keys:check` fails. |

`cache:clear` and `optimize:clear` empty the default store. Give the limiter a
store with its own database table or Redis database, so that an upgrade does not
reset quotas and lockouts ([setup](../README.md#give-the-quotas-their-own-store)).
`api-keys:check` warns when both share their storage.

Laravel's database cache deletes an expired row only when the same key is read
again. The package schedules `api-keys:prune-quotas` hourly to delete the others, so
Laravel's scheduler must run ([details](../README.md#give-the-quotas-their-own-store)).

Prefer Redis for keys with a high request rate. With minute, day and month
quotas, the database store runs about 17 cache queries per authenticated request and
locks one row per window. Redis runs one script per window.

A custom store can supply a shared Laravel cache lock or bind its own
`AttemptLimiterContract`. The concurrency tests exercise the normal authenticator
with repeated request batches against Redis, MySQL and PostgreSQL.

## Deployment checklist

- Require HTTPS and configure Laravel's trusted proxies before deriving
  the client address from the request. Confirm that the address seen by
  the application belongs to the client.
- Throttle the API routes in the product as well. A request with a valid key
  that the package refuses with 403 (scope, restrictions, perimeter or
  resources) or 401 (wrong binding) is charged to neither the key's quota nor
  the failed-attempt limit, and each one costs a lookup and the authorizer calls.
- Limit how many entries a key may hold in `ip_allowlist` and in each list
  of `restrictions` when the product saves them (a hundred is ample). The
  package reads every entry on each request, and the allowlist before it
  checks the secret.
- Bind the product's authorization policy to the verified organisation UUID
  and apply the live credential perimeter to the protected queries.
- Configure a shared atomic cache store that a cache clear does not empty, set the application timezone to UTC,
  and run `php artisan api-keys:check` against the writer database.
- Review credential expiry and per-key quotas, and schedule
  `api-keys:notify-expiring` if the product sends notices. Keep the claim
  lease above the longest expected delivery time.
- Redact authorization headers, bearer token DTOs and digest columns from
  logs and error reporting. Revoke exposed credentials or replace their
  secrets with zero grace.
- The Laravel service provider registers redacting Symfony VarDumper casters
  for package credential holders. Use public key IDs in logs. Raw exports
  such as `var_export()`, array casts and reflection can still read public
  credential properties.
- Omit expiry-notice claim bindings from the product's SQL logging and query
  exception reports. Use the public key ID for logging.
- Revoke a person's own API keys in the same operation as their OAuth grants.
  When the person is deactivated, use the reason `admin` with `revoked_by` set
  to the administrator, or `system` when no person acts (directory sync or a
  machine API). On account recovery, use `security`. A revoked row is refused
  whatever the secret, and reactivation never restores it. Organisation and
  service keys the person does not own stay valid.

## Cryptographic inventory

The package issues random bearer credentials and stores digests. It has no
encryption, signatures, asymmetric keys, JWTs, JWKS, key IDs for signing
algorithms, or key derivation.

| Material | Algorithm or size | Storage and lifetime |
| --- | --- | --- |
| API key secret | 32 base62 characters from `random_bytes()` with rejection sampling, about 190.5 bits | Plaintext shown once. Rotation replaces the secret. |
| Public token prefix | 8 random base62 characters after the product and environment prefix, about 47.6 bits | Case-exact `key_prefix`, retained on canonical rotation. |
| Current and grace digests | Unkeyed SHA-256 by default. SHA-384 and SHA-512 are supported. Each covers the full bearer token and includes its algorithm and format tag. | Case-exact `key_hash` and `previous_key_hash` hold 255 characters each. A tagged SHA-512 digest takes 140. The current algorithm column accepts at least 64 characters. |
| Digest verification | PHP `hash_equals()`, with a dummy comparison on a miss | Verification only. A grace digest is usable until its deadline. Rotation keeps a grace digest only when the current one verifies under the row's token version and algorithm. |
| Token checksum | CRC32 encoded as 6 base62 characters | Present in version 2 tokens for typo detection and scanning. It adds no authentication strength. |
| Expiry claim owner | 16 random bytes encoded as 32 hex characters | A fresh `expiry_notice_claim_token` per claim. Cleared on success or release. |
| Legacy warning lease owner | Laravel cache lock owner | Fresh per lease in `api-keys.cache_store`. |
| Legacy bearer formats | Product-defined token, imported bare SHA-256 supported | Reissue into a canonical token at rotation. The configured cut-off ends legacy acceptance. |
| Key public ID | Product-issued UUIDv7 | Permanent credential identifier. UUIDv7 includes issuance time. |

Use the [reader-first rollout](decisions/2026-12-01-self-describing-key-digests.md)
when enabling a new digest algorithm. Products keep the set of supported
algorithm names open and persist the value supplied on issuance and rotation.
