# Changelog

All notable changes to **laravel-api-keys** (`qiick/laravel-api-keys`) are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

**Public Suffix List refreshes.** Any release can ship a refreshed snapshot of
the Public Suffix List. A newly listed suffix makes stored origin wildcards over
it parse as denied, so those keys stop authenticating after the upgrade (fail
closed). Every release entry says whether the list changed and which suffixes
were added; see UPGRADING.md.

## [Unreleased]

## [1.0.0-rc.13] - 2027-01-02

### Security

- **Secrets in diagnostics.** Redact host records in authentication and rotation stack frames. Native PHP serialization now refuses authentication results and API key record and repository test doubles. Their native debug and JSON output omit credential state (#231).
- **Dump casters.** Redact credential state in Laravel's `dump()` and in Symfony VarDumper's default cloners after package registration (#231).

### Upgrade notes

- `serialize()` and `unserialize()` throw `LogicException` for `AuthenticationResultData`, `InMemoryApiKeyRecord` and `FakeApiKeyRepository`, and `json_encode()` of an authentication result or fake repository has a new shape. See [UPGRADING](UPGRADING.md#100-rc13).
- There are no schema or contract signature changes.

## [1.0.0-rc.12] - 2026-12-31

### Added

- **Revocation reasons.** `ApiKeyRevocationReasonEnum` gains `signed_out_everywhere`, `two_factor_reset`, `two_factor_disabled`, `sessions_revoked` and `admin_grant`, so it again covers every mcp-oauth reason and `ApiKeyRecordContract::revocationReason()` reads them instead of returning null. A `match` over the enum needs arms (or a default) for them (#227).

### Changed

- **Project governance.** The governance and contribution guides document maintainer responsibilities and private reporting. The code of conduct includes the full Contributor Covenant 2.1 (#224).
- **Public API.** `ApiKeysServiceProvider::validateConfiguration()`, `wholeNumberSetting()`, `booleanSetting()` and `configuredExpiryRecipients()` are marked `@internal`; `docs/public-api.md` now names public constants and readonly properties as part of the public API (#227).
- **Docs.** `SECURITY.md` says CVE IDs are added to the advisory once GitHub assigns them, and the deployment checklist in `docs/security.md` asks products to revoke a person's own keys on deactivation (`admin`, or `system` when no person acts) and on account recovery (`security`) (#227).
- **Standards sync.** Pinned app-ui to `191068cc` (visible agent markers, app-ui #526). HTML maintainer notes in `SECURITY.md` and `CODE_OF_CONDUCT.md` are plain text for Instituta (#225).

### Security

- **Organisation binding.** Document how product middleware resolves the stored API key organisation on routes without an organisation parameter and applies the live credential perimeter (#226).

### Upgrade notes

- An exhaustive `match` over `ApiKeyRevocationReasonEnum` needs arms for the five new cases. See [UPGRADING](UPGRADING.md#100-rc12).
- There are no schema or contract signature changes.

## [1.0.0-rc.11] - 2026-12-28

### Security

- **Exposed keys.** A key with `exposed_at` set is refused as `401 invalid_token`, including a secret still in rotation grace, before revocation completes. `RotationService::rotate()` uses zero grace for an exposed key, so clearing the marker leaves the displaced secret unusable (#218).
- **Export ownership.** When an export row includes `owner_principal_id`, `ApiKeysExporter` treats it as owned only if the value matches one of the subject's IDs. A null value makes the row an attributed reference at most. Rows without the column keep the adapter's direct ownership check (#219).
- **Failed-attempt limit.** Requests with a missing, empty or invalid client address share one fallback bucket at the configured limit instead of skipping the limit, and receive `429` while it is full (#220).

### Upgrade notes

- Check your export adapter, trusted proxy configuration and exposure handling. See [UPGRADING](UPGRADING.md#100-rc11).
- There are no schema or contract signature changes.
- The bundled Public Suffix List snapshot is unchanged.

## [1.0.0-rc.10] - 2026-12-27

### Changed

- **Notices.** The default expiry and legacy-format mails print at most 80 characters of the key's name under the label `Key name (free text)`.

### Fixed

- **Origin wildcards.** The first wildcard lookup loads the public suffix list once per application container for reuse by later lookups.

### Security

- **Erasure contract.** An erasure adapter selects credentials by ownership, trusted key UUIDs and creator or revoker references. `ApiKeysEraser` passes `$identifiers` only to adapters that implement the new `ApiKeyLinkedTextErasureRepositoryContract`; other adapters receive an empty list.
- `docs/security.md` asks products to limit the number of entries in `ip_allowlist` and `restrictions`. The reference schema explains that a missing resource `values` field denies the key and an empty list allows nothing for that entry.

### Upgrade notes

- Update your erasure adapter if you copied or followed the earlier reference, and pass only verified email addresses and system-recorded IP addresses as `$identifiers`. See [UPGRADING](UPGRADING.md#100-rc10).
- The bundled Public Suffix List snapshot is unchanged.

## [1.0.0-rc.9] - 2026-12-26

### Added

- **`api-keys:prune-quotas`.** Deletes the expired quota and failed-attempt rows of a database cache store in chunks. The
  package schedules it hourly on one server. `--dry-run` only counts the rows.

### Changed

- **Security guide.** The deployment checklist in `docs/security.md` says that the product must throttle its API routes itself: a request with a valid key that is refused for its scope, restrictions, perimeter, resources or binding is charged to neither the key's quota nor the failed-attempt limit.
- **Support policy.** `SECURITY.md` says how long a major version is supported. The current major version gets every fix. The previous one gets security fixes for 6 months after the next one ships, and never past the end of security support of the newest Laravel version it supports. New Laravel versions are added in minor releases.

### Fixed

- **`api-keys:check` and the default cache store.** When the quotas have their own store, the check no longer fails
  because `CACHE_STORE` is `null`, and it prints a warning when the default store cannot be built, for example
  `dynamodb` without the AWS SDK.
- **Recovery from a refused config cache.** `config:clear`, `config:cache`, `optimize:clear` and `optimize` run when the
  cached config holds a value that the installed version refuses. Every other command and request still fails at boot,
  and `config:cache` still refuses to store such a value.
- **Quotas after a database restore.** The per-key counters and the first-use counter are named after the key's public ID.
  A new key no longer inherits the quota of an earlier key that had the same internal ID, for example after
  a restore from backup or `migrate:fresh`.
- **Erasure after a store change.** `ApiKeysEraser` also deletes the counters a key left in the default cache store
  before the quotas moved to `API_KEYS_CACHE_STORE`, and the counters earlier releases named after the internal ID.

### Upgrade notes

- Run Laravel's scheduler if the quotas are in a database store. The first run deletes all rows that have expired so far.
  Set `quotas.schedule` to `false` in `config/api-keys.php` to schedule the command yourself. A config published
  earlier uses the default, `true`.
- The minute, day and month windows of every key start again once, because the counters have new names. See
  [UPGRADING](UPGRADING.md#100-rc9).
- The bundled Public Suffix List snapshot is unchanged.

## [1.0.0-rc.8] - 2026-12-24

### Changed

- **Deploy check.** `api-keys:check` warns when `cache:clear` or `optimize:clear` would empty the store that holds the quotas or the sent legacy-format warnings. The exit code does not change.

### Fixed

- **First use.** `UsageSideEffectContract::afterRecorded()` receives `wasFirstUse = true` once per key. Concurrent first requests on a new key all received it before.
- **Expiry notices.** `api-keys:notify-expiring` no longer stops when recording or releasing one notice fails, for example on `database is locked`. It prints a `recording_failed` or `release_failed` line, counts the notice as failed and continues with the other keys. The same applies to legacy-format warnings. A listener that throws after a recorded notice is printed as `listener_failed`; the notice still counts as sent.
- **Legacy-format warnings.** The record of sent warnings moves from the default cache store to `api-keys.cache_store`, so a dedicated store keeps it with the quotas when the application cache is cleared. The eraser clears both stores.
- **Rotation and issuance.** `RotationService::rotate()` and `LifetimeAssertionService::assertAllows()` refuse an expiry that is not in the future. A key could be rotated onto a past expiry and then never be rotated again.
- **Rotation grace.** The app fails at boot, and `api-keys:check` exits 1, when `rotation_grace_hours` is above `rotation_max_grace_hours`. The grace silently became zero before, so the old secret stopped working at once.
- **Setting limits.** `expiry.notice_days` and `legacy.warn_days_before` accept at most 36,500, `rotation_grace_hours` and `rotation_max_grace_hours` at most 8,760, and `expiry.claim_lease_seconds` at most 86,400. Larger values passed `api-keys:check` and crashed at use.
- **Documentation in the install.** The Composer package now contains `UPGRADING.md`, `SECURITY.md` and `docs/`, which the README and `api-keys:check` point to. `llms.txt` links to these files instead of the `develop` branch, so an agent reads the documentation of the installed version. The contributor file `GOVERNANCE.md` is no longer in the package.

### Upgrade notes

- Set `API_KEYS_CACHE_STORE` to a store with its own database table or Redis database as described in [UPGRADING](UPGRADING.md#100-rc8). Without it, each cache clear resets the day and month quotas and `api-keys:check` prints a warning. A database store needs Laravel's `cache_locks` table on its connection. Changing the store restarts the current quota windows once, and a legacy-format warning that was already sent can be sent once more.
- Check these variables before you deploy: `API_KEYS_ROTATION_GRACE_HOURS` (24 by default) must not exceed `API_KEYS_ROTATION_MAX_GRACE_HOURS`. If you set the maximum to 0 to disable the grace, set `API_KEYS_ROTATION_GRACE_HOURS=0` too.
- The bundled Public Suffix List snapshot is unchanged.

## [1.0.0-rc.7] - 2026-12-23

Security: fixes [GHSA-q7j7-787f-6jrg](https://github.com/qiick-io/laravel-api-keys/security/advisories/GHSA-q7j7-787f-6jrg)

### Changed

- **Contributing:** a pull request now records its changes in its own file in `changelog.d/` instead of `CHANGELOG.md`. The release pull request folds the files into the new version section. CI fails when a pull request adds lines under `[Unreleased]`.
- `api-keys:notify-expiring` exits 1 when expiry notices or legacy-format warnings were due and every one of them failed. It exited 0 before.

### Fixed

- `api-keys:check` warns when the quota store is a file SQLite database without `IMMEDIATE` transactions and a busy timeout. Concurrent requests could be answered 503 there while the check reported a ready store.
- The README names the `notifications` table that the default notices need.
- UPGRADING.md names `IpAllowlistService::isValidEntry()`.

### Security

- **IP allowlist.** An IPv4-mapped entry with prefix `/96` (`::ffff:0:0/96`) no longer matches every IPv4 client. It is now an invalid entry, like shorter mapped prefixes.

### Upgrade notes

- An allowlist that holds an IPv4-mapped `/96` entry now refuses its key from every address. To allow all IPv4 addresses, write `0.0.0.0/0`. `IpAllowlistService::isValidEntry()` refuses the mapped form in new input. Review stored allowlists before you upgrade: see [UPGRADING](UPGRADING.md#100-rc7).
- The scheduler now reports `api-keys:notify-expiring` as failed when no notice could be sent. If you use the default notifications, create Laravel's `notifications` table.
- With a SQLite quota store, set `transaction_mode` to `IMMEDIATE` and a `busy_timeout` on its connection.
- The bundled Public Suffix List snapshot is unchanged.

## [1.0.0-rc.6] - 2026-12-23

### Upgrade notes

- Run `php artisan api-keys:check` before deploying. It now checks the store
  behind failover and memoized stores, and exits 1 for `array` in
  `production`. See [UPGRADING](UPGRADING.md#100-rc6).
- The bundled Public Suffix List snapshot is unchanged.

### Changed

- README and install docs no longer pin the current release candidate. Install with `qiick/laravel-api-keys:^1.0@rc` until `1.0.0`. The Packagist badge includes prereleases.

### Fixed

- `api-keys:check` validates the store the cache limiter actually uses,
  including memoized and nested failover stores. It rejects `array` in
  `production` and `null` in every environment. It warns about `file` and
  in-memory SQLite stores.

## [1.0.0-rc.5] - 2026-12-22

Security: fixes GHSA-xv4f-7x24-x8gj

### Upgrade notes

- Verify the quota cache store with `php artisan api-keys:check`. Requests
  that exceed a quota receive HTTP 429. See [UPGRADING](UPGRADING.md#100-rc5).
- The bundled Public Suffix List snapshot is unchanged.

## [1.0.0-rc.4] - 2026-12-22

### Upgrade notes

- The Public Suffix List snapshot is refreshed. Stored origin wildcards over
  newly listed suffixes fail closed. See [UPGRADING](UPGRADING.md#100-rc4).

### Changed

- Refreshed the bundled Public Suffix List to the 2026-12-21 upstream
  snapshot. It adds 159 plain rules and 11 wildcard rules and removes
  17 plain rules. API keys with stored origin wildcards over newly listed
  suffixes fail closed. See [the upgrade guidance](UPGRADING.md#every-release-public-suffix-list-refresh).

<details>
<summary>Public Suffix List rules added and removed in this release</summary>

**Plain rules**

`1sol.pk`, `abasthan.app`, `agent37.app`, `agental.site`, `agric.bw`,
`aiwebinfra.app`, `ap-southeast-2.convex.cloud`, `ap-southeast-2.convex.site`,
`apac.smithbox.dev`, `api.myxclade.com`, `app.layerbase.tech`, `applippli.site`,
`apps.aos.qa.quanticxusercontent.com`, `apps.aos.quanticxusercontent.com`,
`apps.arraylake.app`, `apps.mistral.run`, `artifen.site`, `atoms.world`,
`aws.smithbox.dev`, `azure.smithbox.dev`, `bbroot.com`, `bg5.net`,
`bigscoots-staging.com`, `bkk1.xverstorage.com`, `blacktops.app`, `blacktops.page`,
`bonto.page`, `bot.cd`, `brainerce.app`, `c-om.kr`, `c-om.us`,
`ca-central-1.convex.cloud`, `ca-central-1.convex.site`, `cans.page`,
`cloud.mistral.run`, `clusterz.app`, `codara.cloud`, `codigate.app`, `ctfd.io`,
`cutveysites.com`, `deed.page`, `deepdynamic.space`, `digicompute.dev`,
`draftbit.dev`, `draftbit.page`, `dyn.ninja`, `editor-canvas-dev.weweb.app`,
`editor-canvas.weweb.app`, `ee.cd`, `elf.site`, `entrypages.net`,
`eu.smithbox.dev`, `eu.vesence.app`, `eureka.zone`, `faable.link`,
`ferrite.run`, `flypod.page`, `foundable.app`, `frame.awenusercontent.com`,
`framersandbox.com`, `freshasite.com`, `frmr.app`, `frmr.build`, `frmr.link`,
`frmr.run`, `fs.kg`, `fusebase.site`, `getadri.app`, `gitmoap.page`,
`greybull.site`, `here-apps.io`, `hidns.cc`, `hosting.agentlab.run`,
`hostney.app`, `hostney.cloud`, `html2site.com`, `infusion-ai.cloud`, `int.yt`,
`ipdisk.co.kr`, `iptime.org`, `is-a.si`, `is.here.io`, `kgdrop.com`, `kk5.uk`,
`l.cd`, `lambforge.app`, `lancert.dev`, `layerbase.tech`, `lifedb.host`,
`liveme.page`, `localhost.cc`, `louped.dev`, `louped.page`, `lumi.ing`,
`mazeusercontent.co`, `me.bw`, `meetsurge.page`, `meticulous-preview.app`,
`miovisionusercontent.com`, `mydoo.page`, `mysoftr.app`, `mythex.app`,
`myxclade.com`, `nanou.page`, `neolo.app`, `nl0.net`, `on.spaceapp.dev`,
`onakuru.app`, `onamp.dev`, `one9x.app`, `onhomemade.com`, `onstacks.site`,
`path.build`, `pdaspace.cz`, `phronsandbox.com`, `phronusercontent.com`,
`plurabase.app`, `preview.vekrunapp.com`, `production.weweb.app`,
`pub.atoms.world`, `pymaia.app`, `relumesite.ai`, `rigaway.app`, `runable.site`,
`runable.tech`, `runkeg.dev`, `shipo.dev`, `shipstatic.com`, `shop.bw`,
`sites.aspirethemes.com`, `skyscribe.site`, `smithbox.dev`, `softr.app`,
`spheron.live`, `staging.weweb.app`, `staticrun.app`, `statikcms.app`,
`suddn.page`, `thefusebase.app`, `threadedstack.dev`, `tnas.online`,
`tun.unrent.page`, `uk.app`, `unrent.page`, `us.vesence.app`, `usercontent.me`,
`var.re`, `vesence.app`, `visordeploy.com`, `wirechunk.site`, `withamp.app`,
`wolkie.dev`, `wwxx.uk`, `xport.free`, `xport.host`, `xport.sh`, `zite.so`,
`zz.ac`, `zzo.kr`.

**Wildcard rules**

`*.airoapp.ai`, `*.hercules.cloud`, `*.host.cloud`, `*.litng.ai`,
`*.loop32.app`, `*.sbox.sh`, `*.shared.atlassian-3p-us-gov-mod.com`,
`*.shared.atlassian-3p.com`, `*.shared.atlassian-isolated-3p.com`, `*.strw.app`,
`*.xver.run`.

**Removed rules**

`1kapp.com`, `adimo.co.uk`, `appchizi.com`, `applinzi.com`, `diadem.cloud`,
`hercules-app.com`, `leapcell.app`, `leapcell.dev`, `leapcell.online`,
`mircloud.host`, `mircloud.ru`, `mircloud.us`, `nett.to`, `ntdll.top`,
`sinaapp.com`, `vipsinaapp.com`, `wafflecell.com`.

</details>

## [1.0.0-rc.3] - 2026-12-21

### Upgrade notes

- Review environment-backed defaults in older published configs and the queue settings for custom expiry and legacy-format notifications. The Public Suffix List snapshot is unchanged. See [UPGRADING](UPGRADING.md#100-rc3).

### Fixed

- Older published configs now use the shipped environment-backed defaults
  for missing nested settings when building configuration. Explicit settings
  and existing configuration caches keep their values.
- If an expiry notification constructor throws, the command releases its
  claim and continues processing other notices.
- Expiry notices and legacy-format warnings that implement `ShouldQueue` now
  run in one job per notice, using the notification's shared queue settings
  for all recipients and channels. The worker records success after sending.
  Exhausted jobs leave the notice eligible for a later run, and jobs that run
  after a successful delivery skip that notice. Synchronous delivery still
  counts toward the command's `sent` summaries, with a separate `queued`
  count for notices dispatched to asynchronous connections.

## [1.0.0-rc.2] - 2026-12-17

Second 1.0 release candidate. Public Suffix List unchanged since 1.0.0-rc.1.

### Upgrade notes

- From `1.0.0-rc.1` there is nothing to do: no config, schema, export or
  contract change. See [UPGRADING](UPGRADING.md#100-rc2).

### Changed

- `SECURITY.md` names `1.x` as the first supported stable line, with its end
  date set at the `1.0.0` release, states that `0.1.0` and `0.2.0` are no
  longer supported, and aligns the security-updates section with the fleet policy:
  separate patch releases, a CVE ID on every advisory, and an SBOM with build
  provenance on every release (fleet F38, F41).
- The standards pack and the reusable drift, release SBOM and PR title
  workflows are pinned to one app-ui commit. PR titles accept the `security`
  type. `qiick-standards.json` records F37 and F45 as adopted (fleet F36,
  F45).
- The public names reviewed against the fleet naming rules stay as they are
  for 1.x; the exceptions are recorded in the 1.0 checklist decision, and an
  architecture test fails on any new unsuffixed class that is not listed. No
  class, method, config key, export row or schema changed.

## [1.0.0-rc.1]

First 1.0 release candidate. Public Suffix List unchanged since 0.3.0-beta.4.

### Upgrade notes

- Use Illuminate 12.77 or later on Laravel 12. Laravel 13 remains supported.
- Remove zero rate-limit sentinels and validate the deployment values before
  caching configuration. Follow the [RC upgrade notes](UPGRADING.md#100-rc1).

### Added

- Root `llms.txt` and a README "what / who / not for" section so agents, GitHub and Packagist share one description.
- Added a product migration stub and an installation quick start (#142).
- Organisation-scoped key bindings, an indexed restrictive ceiling principal
  FK in the reference schema, and organisation-scoped export and erasure (#132).
- `Export\ApiKeysExporter` and `Contracts\ApiKeyExportRepositoryContract`:
  the GDPR Art. 15 / 20 export of one person's credentials
  (fleet F37). It mirrors `ApiKeysEraser` (same arguments, same stores),
  writes nothing and leaves out token hashes, claim tokens and internal IDs.
  Ownership is read from the current rows, each owned key yields a
  `provided` and an `observed` row, and the cache is never touched: attempt
  counters and warning markers are excluded as short-lived operational data
  (the eraser still removes them).
  `tests/Export` is its conformance suite (#125).
- `ApiKeyRevocationReasonEnum::Client`, `Expired` and `Security`: the enum is
  now the superset of mcp-oauth's revocation reasons that grant rows need, and
  a test pins it (#125).
- `docs/public-api.md` states the interface evolution policy: every contract
  can be implemented by the app, so a new method or parameter is a major
  change (#125).

### Changed

- Classified `API_KEYS_USAGE_BYPASS_ON_IP_CHANGE` as usage write tuning.
  It defaults to recording a changed, known IP immediately after successful
  authentication, with independent IP restrictions and quotas.
- `api-keys:check` now rejects database defaults for `token_version` and
  `hash_algorithm`. Hosts must write the format returned by the codec.
- Product quota decisions use null for unlimited and reject zero or negative
  limits. Key event constructors require an explicit nullable
  `organisationId`. The table stub requires explicit `token_version` and
  `hash_algorithm` values on insert (#144).
- **Pre-RC beta table reset (#142).** Update the product's create migration to
  use at least 64 characters for `hash_algorithm`, then recreate the disposable
  beta `api_keys` table and reissue credentials. Follow
  [Upgrading from a beta](UPGRADING.md#upgrading-from-a-beta) for data retention
  and deployment verification. The package does not run an upgrade migration.
- API key records expose their display name. The expiry query takes a UTC lower
  and upper bound. Notifications and immutable key events use public UUIDs, with
  the organisation UUID on scoped events (#142).
- The PHP API uses the fleet role suffixes and the quota refusal case is named
  `TooManyRequests`. The wire code remains `too_many_requests` (#142).
- **Breaking (product adapters):** key records expose the organisation and
  ceiling, key authorizers enforce the live Access credential perimeter for
  the requested scope, and personal data repositories accept an organisation
  filter. Request contexts require a ceiling by default (#132).
- Require PHP 8.4 or later.

- **Breaking (reference schema):** `uuid` is `public_id` (fleet F8), and
  `ExpiryNoticeClaimSqlService` matches on `public_id` (#125).
- **Breaking:** the 429 translation key `api_keys.rate_limit_exceeded` is
  `api_keys.too_many_requests`, named after its error code (#125).
- **Breaking (reference schema):** `revoked_reason` is `revocation_reason`,
  and `ApiKeyRecordContract::revokedReason()` is `revocationReason()` (#125).
- **Breaking (reference schema):** every date column is `dateTime`, including
  `created_at` and `updated_at` (no database default); case-exact columns use
  `utf8mb4_0900_bin` on MySQL and `utf8mb4_nopad_bin` on MariaDB. Engine tests
  in `tests/Schema` prove both (#125).
- Cache keys carry a version segment: `api-keys:v1:key:`,
  `api-keys:v1:failures:` and `api-keys:v1:legacy-format-warning:` (#125).

- `illuminate/cache`, `illuminate/config`, `illuminate/container` and
  `illuminate/database` are direct requirements; the package used them
  through `illuminate/support` (#121).
- `ExpiryNoticeClaimSqlService::createTable*()` moved to the test suite: products own
  their schema (#121).
- The tracked docs name "the maintainer" instead of a person (#121).

- **Breaking:** every public type carries its role suffix. The thirteen
  contracts end with `Contract`, the six enums move to `Enums\*Enum`
  (`RevocationReason` becomes `ApiKeyRevocationReasonEnum`), `ApiKeyRejection`
  becomes `ApiKeyRejectionException` and `LegacyTokenUsedEvent` becomes
  `ApiKeyLegacyTokenUsedEvent`, like its siblings. `Audit` becomes
  `ApiKeyAuditService`, so it no longer reads as the laravel-audit entry
  class, and `CheckApiKeysConfigurationCommand` becomes `CheckApiKeysCommand`.
  Payloads, enum values and Artisan signatures are unchanged; UPGRADING.md
  maps every name (#118).
- `ApiKeyAuthenticationService`, the service provider and `api-keys:notify-expiring`
  are split into one method per step, the token versions, rate windows and IP
  prefix sizes are named constants, and comments give the reason instead of a
  design-document id. No behaviour changes (#118).
- Pint now requires a blank line before control-flow statements (#118).

### Removed

- `FakeKeyAuthorizer::withRateLimit()`, deprecated in favour of
  `withRateLimits()` (#125).

### Security

- Keep the failed-attempt bucket blocked when a custom counter reports zero
  or negative remaining attempts.
- Require a positive, bounded deployment value for both the failed-attempt
  limit and the default per-key quota. The defaults remain 20 and 60 per minute.
- Refuse failed-attempt limiter instances constructed with a per-IP limit
  outside the same 1–600 range.
- Freeze the generic `401 invalid_token` for IP-denied authentication. Keep the
  `ip_not_allowed` factory available for product-owned paths (#149).
- Rotation keeps no grace (no previous prefix, digest or deadline) when the
  current secret cannot verify: an unsupported `token_version` or
  `hash_algorithm`, or a digest whose form does not fit `hash_algorithm`.
  Before, such a refused secret worked again as the previous secret for the
  grace window, because the grace slot reads the digest's own tag. The new
  `TokenCodecService::isVerifiableCurrentDigest()` states the rule.
- Digests carry their algorithm and format version. Issuance and rotation
  return the algorithm for the current column. Issuance defaults to SHA-256
  and can select SHA-384 or SHA-512. Verification also accepts legacy bare
  SHA-256 and checks each grace digest in its own format (#142).
- Stored zero and negative rate limits refuse authentication. Product forms
  accept null or positive integers for the minute, day and month limits (#142).
- **Breaking (reference schema):** `key_hash` and `previous_key_hash` are
  `string(255)`; widen them before deploying (see UPGRADING.md).
- Numbers and switches read from the environment are no longer cast in
  `config/api-keys.php`: `token_version`, `rotation_grace_hours`,
  `rotation_max_grace_hours`, `usage_throttle_seconds`,
  `default_rate_limit_per_minute`, `expiry.notice_days` and
  `usage_bypass_throttle_on_ip_change`. A typo such as `sixty` used to become
  0 and switch a control off; it now fails at boot, naming the key and the
  variable. Boot stores the checked values back as int / bool (#121).
- The refusal settings (resource metadata URL, translator) live in the
  application container instead of static properties, so they no longer leak
  across Octane requests or queue workers (F4) (#121).
- When the attempt store fails while counting the second or third rate window,
  the windows already counted take the request back (#121).
- A config published with the old casts no longer hides a typo: boot also
  reads the variable itself. Numbers past PHP_INT_MAX and a `token_version`
  other than 1 or 2 fail at boot (#121).
- The refusal overrides (`setTranslator()`, `setResourceMetadataUrl()`) are
  scoped: Laravel drops them between requests and queued jobs (#121).
- The expiry mail escapes the key description, so it cannot add links or
  headings (#121).
- `api-keys:notify-expiring` no longer prints a failed send's exception
  message, which can carry recipient addresses: it prints
  `notification_failed (<exception class>)` and the key's public id (#121).

### Fixed

- Expiry notices skip expired keys. Claim SQL works with prefixed tables and
  alternate public UUID columns. Rotation, usage and notice timestamps are
  normalised to UTC (#142).
- Usage recording truncates valid UTF-8 user agents to 512 characters and
  drops invalid strings before invoking the repository (#142).

- The package configures `ApiKeyAuthenticationService` through contextual bindings
  (a product binding, contextual bindings and `makeWith()` win), so
  `usage_throttle_seconds`, `usage_bypass_throttle_on_ip_change` and
  `default_rate_limit_per_minute` take effect; before, nothing read them (#121).
- `api-keys:check` fails whenever the command would send legacy-format
  warnings and the default cache store cannot hold the legacy-format warning claims (null store, or no
  locks), and warns on the array store (#121).
- `FakeAttemptLimiter::decrement()` never goes below zero and leaves a missing
  counter missing, as the contract says (#121).
- The expiry mail names the key by its description, next to the prefix it
  used to call "Name" (#121).
- The `ApiKeyExpiryNoticeSentEvent` docblock no longer promises that the row
  is marked: another run can take the claim in between (#121).

## [0.3.0-beta.4] - 2026-11-27

Fourth beta: fleet names for events and rate-limit errors, a credential-free
Bearer challenge, and an explicit adoption contract for 1.0. **0.x may still
break;** read UPGRADING.md before adopting: events were renamed, 429 responses
use a new error code, and four adopters have product-specific steps.

Public Suffix List: unchanged since 0.3.0-beta.3.

### Added

- `ApiKeysEraser` and `ApiKeyErasureRepositoryContract` implement the fleet
  erasure contract, with conformance tests and `SubjectErasedEvent` (#44, #87).
- The adoption guide fixes the reference schema and the product upgrade
  contract, with adopter-specific steps for Excubia, Signaculum, Instituta and
  Externa (#97, #101).
- CI uses the shared package compatibility matrix and gates mutation coverage
  for every executable source file (#96, #98, #102, #103).

### Changed

- Public API key event classes now end in `Event` (F5). Update listener
  registrations and event type hints using the mapping in UPGRADING.md
  (#93, #99).
- **Breaking response change:** HTTP 429 responses use `too_many_requests` in
  the fleet JSON error shape (F11). Update clients and response tests as
  described in UPGRADING.md (#94, #100).

### Fixed

- Requests without a Bearer token now receive a `401` challenge with
  `realm="api-keys"` and optional `resource_metadata`, without the `error`
  parameter (RFC 6750 §3.1). The authenticator uses the new
  `ApiKeyRejection::missingToken()` factory and keeps the `invalid_token` JSON
  response and failed-attempt count (#89, #90).
- Expiry notices skip keys revoked between selection and claim (#86, #92).

### Security

- Resource restrictions with an explicitly null mode now deny the key (#88,
  #91).

### Upgrade notes

- Update event imports, listener registrations, dispatchers and fakes to the
  `...Event` names in [UPGRADING.md](./UPGRADING.md#event-names-after-030-beta3)
  (F5), and drain queued jobs still carrying the old classes.
- Update clients, middleware, monitoring rules and response tests to read
  `too_many_requests` from HTTP 429 JSON errors (F11). Accept
  `rate_limit_exceeded` too while older deployments are still rolling out.
- Update challenge assertions: a missing Bearer token now gets `401` with
  `WWW-Authenticate: Bearer realm="api-keys"`, no `error` parameter, and
  `resource_metadata` when configured; the JSON still reports `invalid_token`.
- Products with a custom expiry-notice claim query must add
  `revoked_at IS NULL` to the atomic claim. Repair explicitly null resource
  modes before deploying the stricter decoder.
- Follow the [product adoption steps](./UPGRADING.md#product-adoption-for-10),
  including the ones for Excubia, Signaculum, Instituta and Externa, and bind
  `ApiKeyErasureRepositoryContract` for the fleet erasure orchestrator.

## [0.3.0-beta.3] - 2026-11-26

Third beta: fail-closed JSON shapes and literal `null`, the expiry-notice claim
bound to its run, and the findings from the signaculum and excubia adoptions.
**0.x may still break;** read UPGRADING.md before adopting: `ApiKeyRepository`
changed and `api_keys` gains a column.

Public Suffix List: unchanged since 0.3.0-beta.2.

### Added

- `IpAllowlist::isValidEntry()` validates one allowlist entry by the same rules
  `allows()` applies, for forms that edit an allowlist (#76, #77).

### Fixed

- When the stored `scopes` do not decode, the 403 names the required scope
  (`scope=` in `WWW-Authenticate` and the JSON), like the other
  `insufficient_scope` refusals (#73, #75).

### Security

- A JSON literal `null` stored in `scopes`, `ip_allowlist` or `restrictions`
  denies the key and is reported, as does `null` in a request list field
  (`methods`, `route_names`, `origins`, `referrers`), which used to skip that
  check. SQL NULL keeps its meaning. The authenticator and
  `KeyRestrictions::parse('null')` now agree; the distinction needs the raw
  accessor (`getRawOriginal()`), not the `array` cast (#80, #81).
- A stored `scopes` or `ip_allowlist` that is a JSON object instead of a list
  (`{}` included) denies the key and is reported: decoded to an array, `{}`
  read as an open allowlist. `restrictions` without `v` = 1 (`{}`, `[]`, `''`)
  denies instead of reading as unrestricted. Nested shapes are checked too:
  an object where a list belongs, or the reverse, at any depth denies (#72,
  #74).
- An allowlist prefix written with a leading zero (`/00`, `/024`) is invalid
  and denies the allowlist, instead of reading as `/0` (every address) or
  `/24` (#76, #77).
- The expiry-notice claim is bound to a random claim token
  (`expiry_notice_claim_token`) and to the selected `expires_at`. A run whose
  lease expired can no longer mark or release the next run's claim, and a
  rotation between claim and mark is not stamped as notified. `expires_at` is
  matched within a one-second window (`ExpiryNoticeClaimSql::expiryWindow()`),
  so a different sub-second precision still matches.
  `api-keys:notify-expiring` warns when a sent notice could not be marked, and
  when it claims none of the notices it tried.
  **Contract break** in `ApiKeyRepository`; see UPGRADING.md (#78, #79).

### Upgrade notes

- Implement the new `ApiKeyRepository` claim signatures and add
  `expiry_notice_claim_token` to `api_keys`.
- Return the JSON columns as stored (`getRawOriginal()`), and store SQL NULL,
  not `{}`, `[]` or a JSON `null`, for a key without an allowlist or
  restrictions.
- Remove leading zeros from allowlist prefixes.

## [0.3.0-beta.2] - 2026-11-25

Second beta: Redis is no longer required, and the fixes found while adopting
the package in signaculum and excubia. **0.x may still break;** read
UPGRADING.md before adopting.

Public Suffix List: unchanged since 0.3.0-beta.1.

### Added

- Scope challenge (RFC 6750 §3.1, MCP authorization): the 403 for a key with no
  usable scopes now names the required scope, in `WWW-Authenticate` and in the
  JSON `scope`, like `insufficient_scope` already did.
  `api-keys.resource_metadata_url` (`API_KEYS_RESOURCE_METADATA_URL`, absolute
  https) adds `resource_metadata="<url>"` (RFC 9728) to the `invalid_token` and
  `insufficient_scope` challenges (#65, #66).
- `503 service_unavailable` (`ApiKeyRejection::serviceUnavailable()`,
  `KeyRejectionCode::ServiceUnavailable`) when the attempt store is down: the
  request still fails closed, but with a typed, retryable refusal instead of a
  500. The cause goes to the exception reporter (#42, #57).

### Changed

- The attempt limiter counts with Laravel's own `RateLimiter` on any cache
  store (`api-keys.cache_store`, default store when null): Redis is no longer
  required. The package's Lua and Memcached code is gone. Laravel's
  window-start race is accepted: one reset per window can let a window admit
  up to just under twice its limit (docs/security.md) (#58, #59).
- `api-keys:check` prints the active limiter, fails on the null cache store and
  warns on the file store and on the array store outside tests. It no longer
  fails on the database or file store.

### Fixed

- A store that does not count an attempt (an unreachable Memcached, the null
  store) answers `503 service_unavailable` instead of admitting the request.
- Refunds go through the cache's own `decrement()`, and only for a live
  counter above zero: Memcached refuses `RateLimiter::decrement()` (a negative
  increment). A counter that a raced refund leaves below zero is put back to 0,
  instead of staying at -1 with no expiry and failing every later attempt on
  that bucket.
- `SystemClock` follows Laravel's clock (`Date::now()`, in UTC) inside a booted
  app, so `Carbon::setTestNow()`, `travel()` and a product's `Date`
  configuration apply to expiry, grace and lease checks without binding another
  `Clock` (#62, #64).
- `scripts/update-public-suffix-list.php` refuses an empty or unreadable list
  and writes the snapshot atomically, so a failed download can never ship an
  empty list (#41, #56).

### Security

- Stored `scopes`, `ip_allowlist` and `restrictions` that are not valid JSON
  deny the key and are reported, instead of reading as "no restriction" when
  a product's `array` cast turned them into null (#61, #63, #67).
  `ApiKeyRecord::raw*()` now return the columns as stored; see UPGRADING.md.
- `ApiKeyRejection::insufficientScope()` and `noUsableScopes()` refuse a scope
  that is not a scope atom with `InvalidArgumentException`: it goes into
  `WWW-Authenticate` verbatim, so a product passing quotes or CRLF could inject
  into the header (#67).

### Upgrade notes

- Apps on Redis or Memcached change nothing in their limits. Other stores now
  work instead of failing at the first authentication; see UPGRADING.md for the
  file and SQLite caveats.
- Return `scopes`, `ip_allowlist` and `restrictions` from your `ApiKeyRecord`
  as stored (`getRawOriginal()`), not through the `array` cast.

## [0.3.0-beta.1] - 2026-11-25

First beta after the red-team and standards reviews: atomic limits, a frozen
public API, the full mutation gate and the 1.0 checklist decisions. **0.x may
still break;** read UPGRADING.md before adopting.

Public Suffix List: first snapshot (2026-11-24).

### Upgrade notes

- The default cache store must be Redis or Memcached (array in tests), or bind
  your own `AttemptLimiter`; add `php artisan api-keys:check` to the deploy
  pipeline, which fails on an unsupported store, an unusable codec setting or
  a non-UTC `app.timezone`.
- Replace any `AttemptLimiter` adapter over Laravel's `RateLimiter` and any
  custom `LegacyFormatWarningGate` with the new contracts (UPGRADING.md lists
  every signature).
- `API_KEYS_FAILED_ATTEMPTS_PER_MINUTE`, `API_KEYS_EXPIRY_CLAIM_LEASE_SECONDS`,
  `API_KEYS_LEGACY_WARN_DAYS_BEFORE` and `API_KEYS_MAX_LIFETIME_DAYS` must be
  digits only, or boot fails. `max_lifetime_days` is now enforced on rotation;
  call `LifetimeAssertion::assertAllows()` before inserting a new key.
- Stored `restrictions` with origin wildcards over a public suffix (`*.com`,
  `*.co.uk`, `*.github.io`) or other now-invalid patterns parse as denied:
  narrow them before upgrading.
- Pass `app(FailedAttemptLimiter::class)` to the authenticator so
  `failed_attempts_per_minute` takes effect.
- No database migration: the package ships none.

### Fixed

- `api-keys.failed_attempts_per_minute` now sizes a bound `FailedAttemptLimiter`
  (it was read by nothing), and `api-keys:check` fails on an unusable codec
  setting (empty product prefix, token version other than 1 or 2, unknown
  environment).
- A config published before a nested key existed (`expiry.*`, `legacy.*`) now
  reads that key's package default instead of null: `mergeConfigFrom()` merges
  only the top level, so the provider fills the missing nested keys.
- `api-keys.failed_attempts_per_minute`, `api-keys.expiry.claim_lease_seconds`
  and `api-keys.legacy.warn_days_before` are no longer cast with `(int)`: anything but digits (and below 0 or 1
  respectively) fails at boot, so a typo cannot silently switch the brake off.
- Rate limits and the failed-attempt brake are atomic: the authenticator counts
  first with `AttemptLimiter::hit()` (which now returns the count) and refuses
  over the limit, so concurrent requests can no longer all pass a check made
  before any of them counted. A refused or non-failure attempt is handed back
  with `AttemptLimiter::decrement()`.
- The legacy-format warning no longer consumes its idempotency claim before
  resolving recipients and sending: it follows the expiry-notice protocol
  (resolve, lease claim, send, mark sent or release) with the same lease.
- `api-keys.max_lifetime_days` is enforced by default: the provider binds
  `ConfigLifetimePolicy` unless the product binds its own `LifetimePolicy`,
  and an invalid value fails at boot instead of being cast with `(int)`.

- `RequestRestrictionsEvaluator` no longer allows an exact referrer pattern
  that does not parse against a referer that does not parse either (both
  canonicalised to null and compared equal). `RequestRestrictions` now
  validates its lists on construction, so hand-built instances are checked
  like parsed ones.
- Origin wildcards (`*.example.com`) refuse request hosts with an empty label
  (`a..example.com`, `.a.example.com`), and a wildcard over a public suffix
  is refused as a pattern: `*.com`, `*.co.uk` and private-section suffixes
  such as `*.github.io` or `*.vercel.app`, checked against a bundled snapshot
  of Mozilla's Public Suffix List (`resources/public_suffix_list.php`,
  MPL-2.0, regenerated by `scripts/update-public-suffix-list.php`; a monthly
  workflow opens an issue when upstream changes), as well as wildcards over IP
  literals or ending in a
  dot. The generator splits the list as UTF-8, so IDN rules such as
  `xn--55qx5d.cn` (公司.cn) are kept.
- Rate limits and the failed-attempt brake were still beatable through the
  README's `RateLimiter` adapter (Laravel recreates counters with a
  non-atomic `put()`, the database store is not atomic, and late decrements
  left negative counters). New `CacheAttemptLimiter`, bound by default, counts
  with atomic store primitives (Lua on Redis, `add`/`increment` on Memcached)
  and refuses other stores; it is raced across real processes on Redis and
  Memcached in CI.
- A request refused by a later window gives back the hits it took on the
  earlier windows.
- On Redis, `CacheAttemptLimiter::availableIn()` reads the counter's TTL, so
  `Retry-After` is no longer always 0; on Memcached a window longer than 30
  days is sent as an absolute expiry.
- The legacy-format warning lease is a cache lock with an owner token, so a
  late worker cannot release a lease another worker took over.
- `api-keys.max_lifetime_days` accepts digits only (` 30`, `+30` and `030`
  fail at boot).

### Added

- `docs/dependencies.md` records runtime Composer constraints, usage, maintainers,
  licenses, risks, and exit plans.
- `LifetimeAssertion::assertAllows()`: the lifetime policy check products call
  before inserting a new key (issuance is product-owned); rotation uses it too.
- `api-keys:check` also fails when `app.timezone` is not UTC.
- `docs/public-api.md` lists the frozen public API, guarded by
  `tests/Arch/PublicApiTest.php`; the README has a deprecation policy.
- `docs/decisions/2026-11-24-one-point-zero-checklist.md`.

- `php artisan api-keys:check`: fails (exit 1) when the settings are invalid
  or the cache store cannot back the attempt limiter. Run it in the deploy
  pipeline: boot does not check the store, so artisan keeps working.
- `FailedAttemptLimiter` takes an optional `maxPerMinutePerIpv6Slash48` (at
  least 1; null, the default, is off), a second tier capping failures across
  a whole IPv6 /48.
- `CacheAttemptLimiter`, bound to `AttemptLimiter` unless the product binds one.

### Changed (breaking)

- `RequestRestrictionsEvaluator`, `AppEnvironmentResolver` and
  `RandomBytesSource` are `@internal`: they may change in any release.
- A rotation refused by the lifetime policy now reads "The API key expiry
  exceeds the lifetime policy." (same `InvalidArgumentException`).

- `AttemptLimiter`: `hit()` returns `int`; `decrement(string $key)` added
  (no-op on a missing counter, never below zero); `tooManyAttempts()` removed.
- `FailedAttemptLimiter`: `isBlocked()` / `countFailure()` replace
  `tooManyAttempts()` / `hit()`. It counts failed guesses only, so valid
  requests in flight never take a slot.
- `RateLimitDecision` and `CacheAttemptLimiter::hit()` throw for a window
  shorter than one second.
- `LegacyFormatWarningGate`: `claim($key, $leaseSeconds)` returns an owner
  token or null; `release($key, $ownerToken)` and `markSent($key, $ownerToken)`.
- `RequestRestrictions` throws `InvalidArgumentException` for an invalid list
  or pattern; `ApiKeyAuthenticator` drops its unused `requestRestrictionsEvaluator`
  constructor argument; `IpAllowlist::allows()` accepts a null client IP (denied
  against a non-empty allowlist).

### Tests

- Mutation testing no longer relies on blanket `@pest-mutate-ignore`
  annotations: the remaining ones mark equivalent or uncoverable mutants, each
  with a one-line reason. `RequestRestrictions` joins the per-class 95% gate.

## [0.2.0] - 2026-11-22

Pre-1.0 completeness for the standards review (the maintainer, §7): contracts, schema,
token v2, restrictions, quotas, expiry notices, and claim lease. **0.x may
still break;** read UPGRADING.md before adopting.

### Upgrade notes

- Publish config and adopt `docs/reference-schema.md` into product `create_api_keys`
  migrations (pre-1.0 products): new columns include `token_version`,
  `hash_algorithm`, `previous_key_prefix`, `credential_kind`, `oauth_client_id`,
  `restrictions`, `rate_limit_per_day` / `rate_limit_per_month`,
  `last_used_user_agent`, `last_rotated_at`, `expiry_notified_at`,
  `expiry_notice_claimed_at`, exposure and revocation attribution fields.
- Implement updated contracts: `ApiKeyRecord::publicId()`,
  `ApiKeyRepository::claimExpiryNotice($record, $now, $leaseSeconds)` /
  `releaseExpiryNotice` / `markExpiryNotified`, `KeyAuthorizer::rateLimit()` →
  `list<RateLimitDecision>`, `scopesCreatorMayGrant(ApiKeyRecord, …)`,
  `authorizeResources`, `recordUsage(…, ?string $userAgent, …)`.
- Bind `ExpiryRecipientResolver` for `api-keys:notify-expiring`. Optional:
  `LifetimePolicy`, `CompromisedKeyRevoker`, `LegacyFormatWarningGate`.
- Env / config: `API_KEYS_EXPIRY_NOTICE_DAYS`, `API_KEYS_EXPIRY_CLAIM_LEASE_SECONDS`
  (default 900), `api-keys.token_version` (default 2), `api-keys.max_lifetime_days`.
- New denial: `403 request_not_allowed` (no `WWW-Authenticate`).
- Runtime deps now include `illuminate/console` and `illuminate/notifications`.

### Added

- Token version 2 (CRC32 checksum, GitHub construction) as the default issuance;
  version 1 stays accepted. `token_version` / `hash_algorithm` on the record;
  unknown values fail closed.
- `previous_key_prefix` grace lookup (including legacy → canonical rotations).
- Versioned `restrictions` JSON (`request` + `resources`),
  `403 request_not_allowed`, and `KeyContextFactory`.
- Day/month rate-limit columns; `KeyAuthorizer::rateLimit()` returns a list;
  optional `X-RateLimit-Reset`.
- OAuth grant marking (`credential_kind`) with authenticator and rotation refusal.
- Revocation attribution, metadata/labels, `last_used_user_agent`, exposure fields.
- `api-keys:notify-expiring` command, `expiry_notified_at`, recipient resolver seam,
  `LifetimePolicy` / `CompromisedKeyRevoker` contracts.
- Expanded testing fakes and red-first tests named after standards review items.
- N2: legacy-format T−90 warning via `api-keys:notify-expiring`,
  `LegacyFormatWarningGate`, and `ApiKeyLegacyFormatWarningNotification`.
- `ExpiryNoticeClaimSql` and four-engine CI CAS smoke for the claim lease.

### Changed

- `docs/reference-schema.md` is the full 1.0 reference products adopt: unique
  `key_prefix`, version/hash columns, restrictions JSON, quotas, revocation
  attribution, OAuth grant marking, usage and exposure fields, and the scanner
  regex. Products still own migrations. (#15)
- `ApiKeyRecord` / `ApiKeyRepository` / `KeyAuthorizer` / `UsageSideEffect` contracts
  for the 1.0 surface (`publicId()`, C1 ceiling takes the record, usage takes
  user agent). `ApiKeyAuthenticated::$apiKeyId` is a UUID string. (#16)
- `ApiKeyRepository::claimExpiryNotice` / `releaseExpiryNotice` plus
  `expiry_notice_claimed_at` lease (reclaim after
  `api-keys.expiry.claim_lease_seconds`); `markExpiryNotified` after send.
  Fake uses versioned CAS. (#18)
- Origin/referrer evaluation lowercases scheme and host before compare. (#18)
- Document expiry-notice claim lease risks: app-clock skew can reclaim early;
  a send longer than `claim_lease_seconds` (default 900) can double-notify. (#20)
- README evaluation order matches the post-1.0-completeness authenticator. (#22)

### Fixed

- Concurrent `api-keys:notify-expiring` runs can no longer double-send after a
  lost race on the claim lease; a worker that dies after claim no longer
  suppresses the notice forever. (#18)
- Mixed-case Origin / Referer hosts no longer false-deny against lowercase patterns. (#18)

## [0.1.0] - 2026-11-20

First pre-release. The API may still change before 1.0.0; see UPGRADING.md.

### Added

- `RotationService` (bound with `api-keys.rotation_max_grace_hours`, default cap 168 h): rotates
  from the stored `ApiKeyRecord`, refuses revoked or expired keys and unknown prefixes, keeps one
  previous secret for the grace window (0 = immediate), and turns a legacy key into a canonical one
  (the old legacy token stops working at once). Products lock the row and write every field.
- `Audit::withApiKeyId()`: the `api_key_id` audit property, always the key's public UUID (lowercased,
  nil UUID refused, a conflicting existing value throws).
- Legacy tokens: the `LegacyTokenMatcher` contract (declared secret length, bare stored prefix for
  rotation) with an end-of-life enforced by the package as `min(api-keys.legacy.accept_until,
  matcher)`; `accept_until` must be an absolute ISO-8601 timestamp (offset or UTC `Z`) and is
  validated at boot; `isAccepting()` can stop legacy tokens earlier.
- Events `ApiKeyAuthenticated` and `LegacyTokenUsed` (fired only after successful authentication,
  never carrying secret material); Pest helpers loaded only in development.
- `ApiKeyAuthenticator` with the fixed evaluation order (failed-attempt guard →
  format → lookup + `hash_equals` / dummy miss → revoked/expired → actor → IP →
  scopes narrowed by owner ceiling → rate limit → usage), `ApiKeyRejection`
  (RFC 6750 fleet `{message,error[,scope]}`, translator hook, token redaction),
  `FailedAttemptLimiter`, `BearerTokenExtractor` (no trim, case-insensitive
  scheme), `UsageRecorder` (usage write failures reported, not thrown),
  `#[SensitiveParameter]` on token/secret parameters, contracts and test fakes.
- `IpAllowlist` (IpUtils + IPv4-mapped unwrap, mapped CIDR prefix−96, zone-id
  denied, prefix-range fail-closed) and `Http\ClientIp` (`Request::ip()` only).
- `Scope` / `ScopeSet` with fail-closed `parseStored`, write⊇read, highest-per-resource, and `ArrayScopeVocabulary` test double.
- `TokenCodec` with injectable `Clock` / `EnvironmentResolver` / `RandomSource`
  seams, `GeneratedToken` / `ParsedToken`, live|test issue/parse/hash/match
  (full-token SHA-256 + `hash_equals`, dummy compare on miss), and Fixed*
  test doubles. Service provider binds the production seams and fails when
  legacy matchers are registered without `api-keys.legacy.accept_until`.
- Package scaffold: auto-discovered `ApiKeysServiceProvider`, publishable
  `config/api-keys.php` (tag `api-keys-config`), Pest + Testbench, Pint, PHPStan
  level max, qiick standards pack pinned to app-ui `v0.11.0`, CI matrix
  (PHP 8.3/8.4/8.5 × Laravel 12/13 × lowest/stable) with `composer validate
  --strict`, `composer audit`, and SHA-pinned Actions.

[Unreleased]: https://github.com/qiick-io/laravel-api-keys/compare/v1.0.0-rc.13...HEAD
[1.0.0-rc.13]: https://github.com/qiick-io/laravel-api-keys/compare/v1.0.0-rc.12...v1.0.0-rc.13
[1.0.0-rc.12]: https://github.com/qiick-io/laravel-api-keys/compare/v1.0.0-rc.11...v1.0.0-rc.12
[1.0.0-rc.11]: https://github.com/qiick-io/laravel-api-keys/compare/v1.0.0-rc.10...v1.0.0-rc.11
[1.0.0-rc.10]: https://github.com/qiick-io/laravel-api-keys/compare/v1.0.0-rc.9...v1.0.0-rc.10
[1.0.0-rc.9]: https://github.com/qiick-io/laravel-api-keys/compare/v1.0.0-rc.8...v1.0.0-rc.9
[1.0.0-rc.8]: https://github.com/qiick-io/laravel-api-keys/compare/v1.0.0-rc.7...v1.0.0-rc.8
[1.0.0-rc.7]: https://github.com/qiick-io/laravel-api-keys/compare/v1.0.0-rc.6...v1.0.0-rc.7
[1.0.0-rc.6]: https://github.com/qiick-io/laravel-api-keys/compare/v1.0.0-rc.5...v1.0.0-rc.6
[1.0.0-rc.5]: https://github.com/qiick-io/laravel-api-keys/compare/v1.0.0-rc.4...v1.0.0-rc.5
[1.0.0-rc.4]: https://github.com/qiick-io/laravel-api-keys/compare/v1.0.0-rc.3...v1.0.0-rc.4
[1.0.0-rc.3]: https://github.com/qiick-io/laravel-api-keys/compare/v1.0.0-rc.2...v1.0.0-rc.3
[1.0.0-rc.2]: https://github.com/qiick-io/laravel-api-keys/compare/v1.0.0-rc.1...v1.0.0-rc.2
[1.0.0-rc.1]: https://github.com/qiick-io/laravel-api-keys/compare/v0.3.0-beta.4...v1.0.0-rc.1
[0.3.0-beta.4]: https://github.com/qiick-io/laravel-api-keys/compare/v0.3.0-beta.3...v0.3.0-beta.4
[0.3.0-beta.3]: https://github.com/qiick-io/laravel-api-keys/compare/v0.3.0-beta.2...v0.3.0-beta.3
[0.3.0-beta.2]: https://github.com/qiick-io/laravel-api-keys/compare/v0.3.0-beta.1...v0.3.0-beta.2
[0.3.0-beta.1]: https://github.com/qiick-io/laravel-api-keys/compare/v0.2.0...v0.3.0-beta.1
[0.2.0]: https://github.com/qiick-io/laravel-api-keys/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/qiick-io/laravel-api-keys/releases/tag/v0.1.0
