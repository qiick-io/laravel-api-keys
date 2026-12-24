### Fixed

- **Rotation and issuance.** `RotationService::rotate()` and `LifetimeAssertionService::assertAllows()` refuse an expiry that is not in the future. A key could be rotated onto a past expiry and then never be rotated again.
- **Rotation grace.** The app fails at boot, and `api-keys:check` exits 1, when `rotation_grace_hours` is above `rotation_max_grace_hours`. The grace silently became zero before, so the old secret stopped working at once.
- **Setting limits.** `expiry.notice_days` and `legacy.warn_days_before` accept at most 36,500, `rotation_grace_hours` and `rotation_max_grace_hours` at most 8,760, and `expiry.claim_lease_seconds` at most 86,400. Larger values passed `api-keys:check` and crashed at use.

### Upgrade notes

- Check these variables before you deploy: `API_KEYS_ROTATION_GRACE_HOURS` (24 by default) must not exceed `API_KEYS_ROTATION_MAX_GRACE_HOURS`. If you set the maximum to 0 to disable the grace, set `API_KEYS_ROTATION_GRACE_HOURS=0` too.
