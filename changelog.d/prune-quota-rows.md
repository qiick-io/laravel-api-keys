### Added

- **`api-keys:prune-quotas`.** Deletes the expired quota and failed-attempt rows of a database cache store in chunks. The
  package schedules it hourly on one server. `--dry-run` only counts the rows.

### Upgrade notes

- Run Laravel's scheduler if the quotas are in a database store. The first run deletes all rows that have expired so far.
  Set `quotas.schedule` to `false` in `config/api-keys.php` to schedule the command yourself. A config published
  earlier uses the default, `true`.
