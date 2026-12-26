### Changed

- **Notices.** The default expiry and legacy-format mails print at most 80 characters of the key's name and label it `Name given by the key owner`. The issuer and the organisation recipients get the same mail, and the name is free text the owner wrote.

### Fixed

- **Origin wildcards.** The public suffix list is loaded once per process. Without opcache (Octane on Swoole or RoadRunner, `artisan serve`) each request parsed the whole list again for every wildcard origin of the key, about 2.5 ms each.

### Security

- `docs/security.md` asks products to limit the number of entries in `ip_allowlist` and `restrictions`, and `KeyAuthorizerContract::authorizeResources()` states that a resource entry with no values allows nothing.
