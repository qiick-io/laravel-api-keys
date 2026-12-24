### Changed

- **Deploy check.** `api-keys:check` warns when `cache:clear` or `optimize:clear` would empty the store that holds the quotas or the sent legacy-format warnings. The exit code does not change.

### Fixed

- **Legacy-format warnings.** The record of sent warnings moves from the default cache store to `api-keys.cache_store`, so a dedicated store keeps it with the quotas when the application cache is cleared. The eraser clears both stores.

### Upgrade notes

- Set `API_KEYS_CACHE_STORE` to a store with its own database table or Redis database as described in `UPGRADING.md`. Without it, each cache clear resets the day and month quotas and `api-keys:check` prints a warning. A database store needs Laravel's `cache_locks` table on its connection. Changing the store restarts the current quota windows once, and a legacy-format warning that was already sent can be sent once more.
