# Reference schema (products own migrations)

Products own Eloquent models and tables. Copy the
[create-table stub](../database/stubs/create_api_keys_table.php.stub) into the
product's migrations. The columns below define the storage contract.

Excubia, Signaculum and Instituta put this contract in the migrations that
create their `api_keys` tables while their schema is pre-1.0. Externa adopts
through additive migrations after the package is stable. See the product steps in
[UPGRADING.md](../UPGRADING.md#product-adoption-for-10).

## `api_keys`

| Column | Type | Null | Default | Index | Notes |
| --- | --- | --- | --- | --- | --- |
| `id` | bigint unsigned, auto | no | — | PK | Internal only; never leave the database |
| `public_id` | uuid (v7) | no | generated | unique | Public id from `ApiKeyRecordContract::publicId()` and `api_key_id` in audit; the fleet name (F8) for an id that leaves the database. Externa keeps its established `uuid` column as a declared divergence. |
| `name` | string(255) | no | — | — | Display name |
| `description` | text | yes | null | — | Optional longer copy |
| `key_prefix` | string(32), case-exact | no | — | **unique** | Non-secret lookup prefix; names exactly one row |
| `key_hash` | string(255), case-exact | no | — | unique | Self-describing digest of the full presented token (`$sha256$v=1$<hex>`; bare 64-hex legacy) |
| `token_version` | unsignedSmallInteger | no | — | — | `0` product legacy, `1` canonical, `2` checksum (package issuance default). Persist the value returned on issuance and rotation. |
| `hash_algorithm` | string(64) or wider | no | — | — | Algorithm of the current digest. Persist the value returned on issuance and rotation. |
| `previous_key_prefix` | string(32), case-exact | yes | null | index | Old prefix during grace (incl. legacy → canonical) |
| `previous_key_hash` | string(255), case-exact | yes | null | — | Grace digest after rotation. Tagged values keep their tag, and bare SHA-256 values gain one. |
| `previous_key_valid_until` | dateTime | yes | null | — | Future-dated |
| `credential_kind` | string(16) | no | `'api_key'` | index (`credential_kind`, `revoked_at`) | `api_key` or `oauth_grant` |
| `oauth_client_id` | uuid | yes | null | index | Set iff `credential_kind = oauth_grant` |
| `organisation_id` | uuid | yes | null | index | Immutable lowercase UUID of the exact boundary. Match by this UUID only. Null is installation scope. Keep the row value available for export and erasure after organisation removal. |
| `owner_principal_id` | FK principals (uuid) | no\* | — | index | `restrictOnDelete`; reassign or erase referencing keys before deleting a principal |
| `ceiling_principal_id` | FK `principals.id` (uuid) | yes | null | index | Dedicated Laravel Access `ceiling` principal, with `restrictOnDelete`. Required for a live perimeter key. |
| `created_by` | FK users | yes | null | index | `nullOnDelete` |
| `scopes` | json | no | — | — | Parsed fail-closed by `ScopeSetData` |
| `ip_allowlist` | json | yes | null | — | A JSON list. SQL NULL or `[]` → allow all; JSON `null`, an object (`{}` included) or anything malformed → deny |
| `restrictions` | json | yes | null | — | Versioned object below; SQL NULL → unrestricted; JSON `null` or anything without `v` = 1 (`{}`, `[]` included) → deny |
| `rate_limit_per_minute` | unsignedInteger | yes | null | — | Positive integer or null to use the package default |
| `rate_limit_per_day` | unsignedInteger | yes | null | — | Positive integer or null to omit the 86,400-second window |
| `rate_limit_per_month` | unsignedInteger | yes | null | — | Positive integer or null to omit the 2,592,000-second window |
| `metadata` | json | yes | null | — | Labels under `metadata.labels`; never secrets |
| `expires_at` | dateTime | yes | null | index | Future-dated; index serves the expiry command |
| `expiry_notified_at` | dateTime | yes | null | — | Final success stamp for expiry notices |
| `expiry_notice_claimed_at` | dateTime | yes | null | — | In-flight claim lease (app clock); only non-revoked keys can be claimed. Reclaimable after `api-keys.expiry.claim_lease_seconds` (keep above send latency; NTP-sync workers) |
| `expiry_notice_claim_token` | string(64), case-exact | yes | null | — | Token of the in-flight claim (random, from the command). Mark and release match it and the selected `expires_at`, so a run whose lease expired cannot touch the next run's claim and a rotation is never stamped as notified |
| `last_used_at` | dateTime | yes | null | — | Written via `saveQuietly` |
| `last_used_ip` | string(45) | yes | null | — | |
| `last_used_user_agent` | string(512) | yes | null | — | Package truncates valid UTF-8 to 512 characters and supplies null for invalid UTF-8 or NUL |
| `last_rotated_at` | dateTime | yes | null | — | Rotation-age policy |
| `exposed_at` | dateTime | yes | null | index | Secret-scanning / manual exposure |
| `exposure_source` | string(64) | yes | null | — | e.g. `github_secret_scanning`, `manual` |
| `revoked_at` | dateTime | yes | null | index | Past-event stamp |
| `revoked_by` | FK users | yes | null | index | `nullOnDelete` |
| `revocation_reason` | string(32) | yes | null | — | Package enum values (below); the same name as mcp-oauth's `revocation_reason` |
| `revocation_note` | text | yes | null | — | Free text; never secret material |
| `created_at`, `updated_at` | dateTime | no | — | — | Written by Eloquent from the app clock (UTC); no database default, whose time zone differs per engine |

\* Existing products without principals can keep a nullable owner column behind
their own authorization and revocation adapter. Historic ownerless keys may use
their product's established policy. Deleting an owner must never silently turn
an owned key into an authorized ownerless key. Instituta may map its UUID primary
key to `publicId()` as a declared divergence.

**Case-exact** columns compare byte for byte: a NO PAD binary collation,
`utf8mb4_0900_bin` on MySQL and `utf8mb4_nopad_bin` on MariaDB. MySQL's
`utf8mb4_bin` is a PAD SPACE collation, so `abc ` would still find `abc`.
PostgreSQL and SQLite compare text byte for byte by default. Keep the owner
and attribution indexes explicit so PostgreSQL and SQLite use them too.
`tests/Schema/ReferenceSchemaTest.php` proves both on every engine.

### Value sets (package-backed; products do not invent values)

- **`token_version`:** `0` product legacy (e.g. externa `ek_`), accepted through
  a `LegacyTokenMatcherContract` until `accept_until`. `1` is
  `{product}_{env}_{id}{secret}`. `2` appends a 6-character base62 CRC32
  checksum (GitHub construction) and is the default for new issuance; `1` stays
  accepted. The authenticator checks for a supported row version and parses
  the presented token by its own shape.
- **`hash_algorithm`:** `sha256`, `sha384` and `sha512` are supported today.
  Products must allow additional algorithm names and digest tags in a minor
  release, with readers deployed first. Store the algorithm returned by the
  package and leave digest verification to the package.
- **`key_hash` / `previous_key_hash` format:** each slot names its own algorithm
  and format version as `$algorithm$v=1$<lowercase hex>`. A bare
  64-character lowercase hex digest is the format
  written before the tag (package 0.2 and earlier, product imports) and keeps
  verifying as SHA-256. Any other value (an unknown tag or version, uppercase
  hex, another encoding) never verifies (fail closed). The 255-character
  columns leave room for a later tag, such as a SHA-512 digest (140
  characters), without a table migration
  (`docs/decisions/2026-12-01-self-describing-key-digests.md`).
- **Quota columns:** a stored zero or negative value refuses the request with
  `403 request_not_allowed`. Product forms accept null or an integer of at
  least one. The package accepts a default of 1–6,000 requests per minute.
- **`credential_kind`:** `api_key`, `oauth_grant`.
- **`revocation_reason`:** `user`, `admin`, `owner`, `exposure`, `policy`, `reuse`,
  `reconsent`, `system`, `client`, `expired`, `security`,
  `signed_out_everywhere`, `two_factor_reset`, `two_factor_disabled`,
  `sessions_revoked`, `admin_grant`: a superset of
  mcp-oauth's `RevocationReasonEnum`, because grant rows carry its values
  (`tests/Unit/RevocationReasonSupersetTest.php`).

### Reading the JSON columns

Hand `scopes`, `ip_allowlist` and `restrictions` to the package as stored:
`ApiKeyRecordContract::rawScopes()` and its siblings return
`$this->getRawOriginal('<column>')`. Do not read them through Laravel's
`array` or `json` cast for the package: those casts turn JSON that does not
decode into null, and a null allowlist or null restrictions mean "no
restriction". The authenticator decodes the stored string itself. A value
that does not decode (an empty string included) denies the key
(`invalid_token` for IP allowlists, `request_not_allowed` for restrictions,
or `insufficient_scope` for scopes) and is reported to the exception handler.
So does a JSON object in `scopes` or
`ip_allowlist`, which must be lists (`{}` would otherwise read as an empty,
open allowlist). So does a JSON literal `null`: it is a value someone wrote,
not an absent one. SQL `NULL` keeps its meaning: none for `ip_allowlist` and
`restrictions`, and no usable scopes (deny) for `scopes`; an empty allowlist
`[]` still allows every IP. The model can keep the cast for its own UI code,
but the cast turns both SQL `NULL` and the JSON literal into PHP `null`, so
the `raw*()` accessors must return `getRawOriginal()`.

### Not in this schema

`collection_slugs`, `role_id`, `read_only`, `owner_kind`,
`oauth_grant_uuid`, `max_lifetime_days`, and a separate `labels` column. Product
content stays on the product; labels live under `metadata.labels`. The grant id
**is** `api_keys.public_id`. Owner kind is read from the principal.

### Credential perimeter

When using Laravel Access, create `principals` before `api_keys` on the same
connection. Fold the following into unfrozen product create migrations.
For tagged product migrations, use a forward migration.

```php
$table->uuid('organisation_id')->nullable()->index();
$table->foreignUuid('ceiling_principal_id')->nullable()->index()
    ->constrained('principals')->restrictOnDelete();
```

When a route names an organisation, use its verified immutable lowercase UUID
in `KeyContextData`. On an organisation-scoped route without that parameter,
derive the provisional UUID from the matching key's stored `organisation_id`.
Run the product's route throttle before this lookup. Use
`TokenCodecService::prefixOf()` with the current time, then `findCandidatesByPrefix()`
on the key repository. Select the unique row whose current or unexpired grace
digest passes `TokenCodecService::match()`. A shared legacy prefix such as `ek_`
can return several rows, so selecting a row requires a digest match.

Send every candidate lookup outcome through `ApiKeyAuthenticationService::authenticate()`
with the presented bearer token. Supply the derived UUID in `KeyContextData`,
or `null` when the lookup yields no organisation UUID. A presented token that
matches no credential gets the package's generic `401 invalid_token` and counts
toward failed attempts when the limiter applies. Render the authenticator's
rejections through the product's standard mapping, including on lookup misses.

After authentication succeeds, require `$result->record->organisationId()` to
be non-null and equal to the exact UUID used for protected queries. An
installation key with a stored `organisation_id` of `NULL` can authenticate with
a valid ceiling, so reject it explicitly on every organisation-scoped route.
The `null` authentication input only indicates that no boundary was resolved.
Require a verified UUID before any organisation-scoped query. If the route
accepts an organisation header, treat it only as an assertion of that UUID.
Use the generic `ApiKeyRejectionException::invalidCredentialBinding()` rejection
for a missing or mismatched binding or a mismatched header after authentication.

Both the `KeyContextData` constructor and `KeyContextService::fromRequest()`
require a perimeter by default, including for installation scope. Set
`isPerimeterRequired: false` only for an installation route outside Access.
The authenticator checks the binding before consulting the product authorizer.
Keys with a ceiling always
require the live `KeyAuthorizerContract::authorizeCredentialCeiling()`
decision, including keys without legacy resource restrictions. Invalid
bindings return the generic `401 invalid_token` without charging a failed
guess when the secret matched. A live perimeter denial returns
`403 request_not_allowed`.
The reference schema makes stored current prefixes and digests globally unique,
including across tenants.

The product authorizer passes the verified actor, delegation state and
audiences, the key's stored boundary and ceiling, and `isCredential: true`
to Access as `PerimeterActorData`. Map the requested `?Scope $required` to
the product action and require the narrowed `ScopeSetData $granted` to cover it.
If `$required` is null, resolve an explicit action from trusted route policy
and check its scope against `$granted`. Deny whenever this mapping is missing
or ambiguous. For an
individual resource, evaluate the exact `PerimeterRequestData` and record
key with `PerimeterEvaluatorService::allows()`. For a collection or field
projection, use the Access constraint on the protected SQL query before
counting, paging, reading or writing. An empty authorized collection is
valid. Fail closed if the product cannot resolve a required input or
enforce the constraint. Apply the same rule to every surface that accepts
the credential.

Build the local `ResourceCredentialWitnessData` with the credential's stable
identifier and observed binding. If the binding is immutable on the key,
use `versionColumn: 'ceiling_principal_id'` and the observed ceiling UUID as
`version`. Products with a separate binding revision use that revision
instead. The witness guards the protected SQL statement against revocation,
expiry and stale binding. Issue a new approved credential when changing the
ceiling under the immutable binding contract. Secret rotation preserves the
binding and the organisation.

Access intersects complete actor grants, any required live human owner
grants, and complete credential grants at the same boundary. Missing,
inactive, empty or wrong-boundary profiles deny. An explicitly approved
owner-equivalent profile follows the verified human owner's live grants
while its reserved arm is valid. The actor grants, coarse scopes and
remaining key restrictions still apply. Use the
[Access resource grants contract](https://github.com/qiick-io/laravel-access/blob/0ce43e1214c1d4ce4cf2bb0d1e4f885ca9f44379/docs/resource-grants.md#live-subjects-tenant-boundary-and-credentials)
for provisioning, owner-equivalence and protected query rules. The
application joins the two packages through its authorizer and Access actor
resolver.

#### Product conformance probe

Run `Qiick\ApiKeys\Testing\CredentialCeilingConformanceService` against the
migrated product schema before enabling Access-backed API keys. Seed a key
with an approved ceiling and a live owner, an operation the key can use,
and a ceiling principal in another organisation where the same operation
is reachable. Exercise the real key request path with a fresh request on
every call.

```php
(new CredentialCeilingConformanceService)->assertConforms(
    connection: $keyWriterConnection,
    keyPublicId: $keyPublicId,
    otherCeilingPrincipalId: $otherCeilingPrincipalId,
    requestStatus: $sendKeyRequestInBoundary,
    revokeCeiling: $revokeFixtureCeilingGrant,
    revokeOwner: $deactivateFixtureOwner,
);
```

`requestStatus` receives the requested organisation UUID or null and returns
the real response status. Both revocation callbacks should leave the key
row active so the probe can detect a stale policy. The probe checks the
restrictive FK, verifies a successful request first, then checks missing
and mismatched bindings and live revocations. It rolls back each database
scenario. Use an isolated test database and cache, keep all writes and
requests on the supplied connection, and fake external side effects.
Products with different storage names can pass `table` and `publicIdColumn`.

## `restrictions` JSON (version 1)

```json
{
  "v": 1,
  "request": {
    "methods": ["GET", "POST"],
    "route_names": ["api.v1.posts.*"],
    "origins": ["https://app.example.com"],
    "referrers": ["https://app.example.com/*"]
  },
  "resources": [
    { "type": "collection", "values": ["news"], "mode": "allow" }
  ]
}
```

- Null, or an absent section, means unrestricted. A malformed value, a missing
  or unknown `v` (an empty `{}` or `[]` included), or an unknown key denies
  (fail closed, like `ip_allowlist`).
- Shapes are checked at every depth: the document, `request` and each resource
  entry are objects; `methods`, `route_names`, `origins`, `referrers`,
  `resources` and `values` are lists; `v` is the integer `1`. Any other shape
  (`"request": []`, `"methods": {}` or `null`, `"v": "1"`) denies. Only the
  `request` and `resources` sections may be `null` or absent. An absent list
  within `request` leaves that dimension unrestricted.
- `request` is generic HTTP; the package evaluates it (methods, route names,
  origins, referrers). A denial is `403 request_not_allowed`.
- Origin patterns: exact origin, or `https://*.example.com` (optional port) on
  the host-label boundary with scheme/port exact. Referrer patterns: exact
  string, or path prefix after an exact origin (`https://app.example.com/*`).
  Raw trailing `*` on an origin (`https://app.example.com*`) is rejected at
  parse time so `app.example.com.evil.com` cannot sneak through.
- `resources[].type` is an opaque product string. The package validates the
  shape and hands a `ResourceRestrictionsData` value object to the product.
- An absent `resources[].values` denies the key. An empty `values` list allows
  nothing for that resource entry.
- `mode` accepts only `allow` in version 1. Omitting it defaults to `allow`.
  An explicit null mode denies the key.
- A product keeps **one** authoritative copy of each restriction: either this
  column or its own column, never both written.

## Scanner regex (secret-scanning partners)

Canonical issued tokens (version 1 and 2), for a three-letter product prefix
`ppp`:

```text
\bppp_(?:live|test)_[A-Za-z0-9]{40}(?:[A-Za-z0-9]{6})?\b
```

Version 1 is 40 characters after the prefix (`id` 8 + `secret` 32). Version 2
adds 6 checksum characters. Products substitute their own prefix. Legacy product
formats stay in the product's own patterns.

## Audit property

Every activity written under a key **must** carry `api_key_id` set to the key's
**public UUID** via `Qiick\ApiKeys\ApiKeyAuditService::withApiKeyId`. Never the internal bigint.

## Timestamps

Store in UTC. Products assert `app.timezone = UTC` in a conformance check. Wire
format is RFC 3339. Every date column is `dateTime`, never MySQL `TIMESTAMP`:
`TIMESTAMP` ends in 2038 and converts through the session time zone, and
future-dated columns (`expires_at`, `previous_key_valid_until`) can pass 2038.
Past-event and bookkeeping stamps follow the same rule, so one column type
covers the table.

## Personal data export and erasure

The product's erasure orchestrator resolves `Qiick\ApiKeys\Erasure\ApiKeysEraser`
from the container. Bind `ApiKeyErasureRepositoryContract` to the product's
persistence adapter. The existing authentication repository binding is unchanged.
The eraser uses the adapter's connection and joins an open transaction as a
savepoint. Pass a lowercase organisation UUID to scope the run, or null
for full subject erasure across boundaries. The adapter filters everything
through the stored `organisation_id`, including third-party attribution.
The filter remains valid after removal of the parent.
Adapters without a discriminator throw `OrganisationScopeUnsupportedException`
before writing.
[Fleet erasure standard](https://github.com/qiick-io/app-ui/blob/v0.15.0/standards/rules/erasure.md)

The adapter and orchestrator have these responsibilities.

- Capture the user's principal and API key UUIDs in the encrypted erasure
  request before principal cleanup. Keep the original map of owned key UUIDs to
  internal IDs in that snapshot. Implement
  `keyIdsFromSnapshot($userPublicId, $organisationId)`
  on the adapter to read the map from the current request. The eraser uses
  those IDs for cache cleanup even after the rows have gone, and takes live
  IDs when the same UUID appears in both maps. A scoped call uses only live
  keys and snapshot cache IDs for that boundary. Block new writes for the
  subject and drain in-flight usage and warning work before erasing credentials.
- Match ownership via the principal directory and the trusted public IDs.
  Include direct owners on installations without principals. In `delete`
  mode remove solely owned credentials. In `anonymise` mode keep inert rows:
  revoke them, discard current and previous token material, replace the key
  UUID, and unlink the owner (use an unrelated, non-authenticating principal if
  the foreign key is required). Clear the ceiling link so the later Access
  step can erase the ceiling principal, and preserve the organisation on
  the inert row. Scrub user attribution, usage IP and agent,
  claim data, names, notes, metadata, restrictions, and any other personal
  values. In both modes preserve other owners' keys while unlinking matching
  `created_by` and `revoked_by` references. Clear the revocation note when
  clearing its matching `revoked_by` reference. Select rows through these
  structured links and trusted key UUIDs. A null organisation includes
  linked rows across all boundaries.
  The user row belongs to the product's later access step.
- Use `ApiKeyLinkedTextErasureRepositoryContract` to receive the fleet
  eraser's `$identifiers` list. Keep only email addresses and IP literals in
  that list. Products supply verified emails and recorded IPs. Within linked
  rows, redact whole-token, case-insensitive matches of these values and the
  public UUIDs from the subject and snapshot. Preserve other text, including
  names and usernames. Apply redaction to names, descriptions, retained
  notes, and metadata. Remove metadata entries whose property names contain
  a whole-token match.
- Suppress model events and identifying diagnostics such as query bindings.
  Return accurate row counts, including attribution-only updates, with the same
  counts on a read-only preview. Handle product columns, notification copies,
  jobs, audit and retention through the product's erasure steps.
- Cover custom attempt limiter and warning gate bindings, product-defined
  buckets, stores or prefixes no longer configured, and legacy warning
  markers and leases from previous cutoff settings. The package clears its
  default per-key minute, day, month and first-use counters and timers on
  `api-keys.cache_store` (or the default store), and the current-cutoff
  legacy markers and leases on that store and on the default store. Shared pre-auth IP buckets
  expire after 60 seconds. They can include requests from several users at the
  same network address, so the eraser leaves them to expire and excludes them
  from subject retention counts.

After the outermost commit, the eraser clears the cache entries and dispatches
`SubjectErasedEvent` with aggregate counts. A rollback leaves the cache alone.
If the cache fails after the database commits, retry from the encrypted
snapshot. Mark the step done only after the commit and cleanup return. A dry
run reports prospective counts without erasing or dispatching.

### Export (GDPR Art. 15 / 20)

The product's export orchestrator resolves `Qiick\ApiKeys\Export\ApiKeysExporter`
and calls `export($userId, $userPublicId, $publicIds, $organisationId)` with the same trusted
snapshot it gives the eraser. Bind `ApiKeyExportRepositoryContract` to the
product adapter: `exportForUser()` returns, in one consistent read, the keys
the subject owns now (`owned`) and keys outside that ownership which the subject
created or revoked (`attributed`), read-only. Include `owner_principal_id` on
principal-based rows, including when its value is null. A null value permits
only an attributed reference backed by a creator or revoker match. Adapters
using a direct owner column verify ownership and omit `owner_principal_id`.
The exporter keeps only the documented
columns (see `docs/public-api.md`), so token hashes, claim tokens, internal IDs
and product columns never leave. Observed owned rows include the
organisation and ceiling identifiers. For one organisation, filter both
sets by their stored `organisation_id` and return that column for the
exporter's boundary check. A null argument reads all boundaries. Adapters
without a discriminator throw `OrganisationScopeUnsupportedException`
before querying.

**Excluded from the export: the cache.** The per-key attempt counters (minute,
day and month windows, with their timers) and the legacy-format warning markers
are short-lived operational data: the counters expire within their window
(at most 30 days) and a marker only records that a warning was sent. The
exporter never reads the cache, because a read can itself expire or delete an
entry, and lists the `cache:<store>` stores with no rows so its store names
match the eraser's. The eraser still removes these entries. Products copy this
note into their privacy page (F29 / F37): the export leaves out rate-limit
counters and warning markers, which expire on their own and are erased with
the person.
