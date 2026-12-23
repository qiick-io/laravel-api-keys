### Changed

- `api-keys:notify-expiring` exits 1 when expiry notices or legacy-format warnings were due and every one of them failed. It exited 0 before.

### Fixed

- `api-keys:check` warns when the quota store is a file SQLite database without `IMMEDIATE` transactions and a busy timeout. Concurrent requests could be answered 503 there while the check reported a ready store.
- The README names the `notifications` table that the default notices need.
- UPGRADING.md names `IpAllowlistService::isValidEntry()`.

### Upgrade notes

- The scheduler now reports `api-keys:notify-expiring` as failed when no notice could be sent. If you use the default notifications, create Laravel's `notifications` table.
- With a SQLite quota store, set `transaction_mode` to `IMMEDIATE` and a `busy_timeout` on its connection.
