### Added

- **Revocation reasons.** `ApiKeyRevocationReasonEnum` gains `signed_out_everywhere`, `two_factor_reset`, `two_factor_disabled`, `sessions_revoked` and `admin_grant`, so it again covers every mcp-oauth reason and `ApiKeyRecordContract::revocationReason()` reads them instead of returning null. A `match` over the enum needs arms (or a default) for them.

### Changed

- **Public API.** `ApiKeysServiceProvider::validateConfiguration()`, `wholeNumberSetting()`, `booleanSetting()` and `configuredExpiryRecipients()` are marked `@internal`; `docs/public-api.md` now names public constants and readonly properties as part of the public API.
- **Docs.** `SECURITY.md` says CVE IDs are requested for the three published advisories and added once assigned, and the deployment checklist in `docs/security.md` asks products to revoke a person's own keys on deactivation and account recovery.
