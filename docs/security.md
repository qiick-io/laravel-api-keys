# Attempt limits: Laravel's RateLimiter on the product's cache store

Decision of 2026-11-25 (#58, #59), by the maintainer: the per-key rate limits
and the failed-attempt limiter count with Laravel's own
`Illuminate\Cache\RateLimiter`, on whichever cache store the product picks
(`api-keys.cache_store`, default store when null). The package adds no store
code of its own: no Lua scripts, no Memcached calls, no attempt table. This
replaces the 0.3.0-beta.1 `CacheAttemptLimiterService`, which accepted only Redis and
Memcached.

## The race we accept

`RateLimiter::increment()` creates a counter with `add()`, increments it, and
when the increment returns 1 without having created the key, it resets the
counter with `put()`. That `put()` runs after the increment, and on a loaded
server it can land after the rest of the burst has counted, so the reset can
erase most of the window's count: the next attempts are admitted again until
the counter refills. It happens at most once per window, so a window admits
fewer than twice its limit. With 50 parallel guesses against a limit of 10,
local runs admitted between 10 and 13 per burst, and a slow CI runner admitted
19 over two bursts.

Each extra attempt is one more guess at a key with at least 128 bits of
entropy, so the failed-attempt limiter's purpose (slow down guessing, refuse floods) still
holds. The cross-process tests in
`tests/Database/CacheAttemptLimiterConcurrencyTest.php` hold every store to:

- two bursts in the same window admit, together, at least the limit and less
  than twice the limit (at most one reset per window);
- the next attempt after them is always refused.

## Where the package still fails closed

- The authenticator counts first and compares the returned count with the
  limit; it never checks and then counts in two steps.
- A hit that returns a count below 1 means the store did not count: an
  unreachable Memcached or the null store, where Laravel casts `false` to 0.
  `CacheAttemptLimiterService::hit()` throws and the authenticator answers
  `503 service_unavailable` instead of admitting the request.
- `CacheAttemptLimiterService::decrement()` only takes back a live counter above zero,
  through the cache repository's `decrement()`: `RateLimiter::decrement()` is an
  `increment()` by -1, which Memcached refuses (the refund would be lost).
- A counter can expire between that check and the decrement. Redis, the file
  and the array store then create it at -1 with no expiry, so every later hit
  would count 0 and answer 503 for good. The limiter puts such a counter back
  to 0: the next hit counts 1 and Laravel stores it with a fresh window. Two
  side effects are left: a hit that lands between the two calls answers 503
  once, and the time between the check and the decrement is never counted as a
  refund.
- Any exception from the store (Redis down, database locked) becomes a
  `503 service_unavailable`, reported to the exception handler. The limits are
  never skipped.

## Stores

| Store | Across workers | `api-keys:check` |
| --- | --- | --- |
| Redis, Memcached, DynamoDB | Atomic increments | Passes |
| Database on MySQL or PostgreSQL | Atomic: `lockForUpdate()` inside a transaction | Passes |
| Database on SQLite | Atomic only with `transaction_mode => 'IMMEDIATE'` (read by Laravel on PHP 8.4 and later) and a `busy_timeout` on the connection. Without them, parallel workers get `database is locked` and those requests answer 503 (fail closed). | Passes |
| File | **Not atomic:** `FileStore::increment()` reads, adds and writes back without a lock, so parallel workers on one server can let more attempts through than the limits | Warns |
| Array | Per process: tests only | Warns outside the `testing` environment |
| Null | Keeps nothing: the limits and the failed-attempt limiter would be off | **Fails** |

For production, use Redis, Memcached, DynamoDB, or the database store on MySQL
or PostgreSQL. The choice stays the product's: only the null store fails the
check.

## Deployment checklist

- Require HTTPS and configure Laravel's trusted proxies before deriving
  the client address from the request. Confirm that the address seen by
  the application belongs to the client.
- Bind the product's authorization policy to the verified organisation UUID
  and apply the live credential perimeter to the protected queries.
- Configure a shared atomic cache store, set the application timezone to UTC,
  and run `php artisan api-keys:check` against the writer database.
- Review credential expiry and per-key quotas, and schedule
  `api-keys:notify-expiring` if the product sends notices. Keep the claim
  lease above the longest expected delivery time.
- Redact authorization headers, bearer token DTOs and digest columns from
  logs and error reporting. Revoke exposed credentials or replace their
  secrets with zero grace.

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
| Legacy warning lease owner | Laravel cache lock owner | Fresh per lease in the default cache store. |
| Legacy bearer formats | Product-defined token, imported bare SHA-256 supported | Reissue into a canonical token at rotation. The configured cut-off ends legacy acceptance. |
| Key public ID | Product-issued UUIDv7 | Permanent credential identifier. UUIDv7 includes issuance time. |

Use the [reader-first rollout](decisions/2026-12-01-self-describing-key-digests.md)
when enabling a new digest algorithm. Products keep the set of supported
algorithm names open and persist the value supplied on issuance and rotation.
