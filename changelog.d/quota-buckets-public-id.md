### Fixed

- **Quotas after a database restore.** The per-key counters and the first-use counter are named after the key's public ID.
  A new key no longer inherits the quota of an earlier key that had the same internal ID, for example after
  a restore from backup or `migrate:fresh`.
- **Erasure after a store change.** `ApiKeysEraser` also deletes the counters a key left in the default cache store
  before the quotas moved to `API_KEYS_CACHE_STORE`, and the counters earlier releases named after the internal ID.

### Upgrade notes

- The minute, day and month windows of every key start again once, because the counters have new names.
