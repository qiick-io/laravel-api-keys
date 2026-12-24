### Fixed

- **Expiry notices.** `api-keys:notify-expiring` no longer stops when recording or releasing one notice fails, for example on `database is locked`. It prints a `recording_failed` or `release_failed` line, counts the notice as failed and continues with the other keys. The same applies to legacy-format warnings. A listener that throws after a recorded notice is printed as `listener_failed`; the notice still counts as sent.
