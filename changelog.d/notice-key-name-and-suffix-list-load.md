### Changed

- **Notices.** The default expiry and legacy-format mails print at most 80 characters of the key's name under the label `Key name (free text)`.

### Fixed

- **Origin wildcards.** The first wildcard lookup loads the public suffix list once per application container for reuse by later lookups.

### Security

- `docs/security.md` asks products to limit the number of entries in `ip_allowlist` and `restrictions`. The reference schema explains that a missing resource `values` field denies the key and an empty list allows nothing for that entry.
