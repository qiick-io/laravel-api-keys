# Security Policy

## Supported versions

| Version | Security fixes |
| --- | --- |
| Latest tagged prerelease | Best effort during the prerelease period. |
| Earlier tags | Upgrade to the latest beta for current fixes. |
| `develop` | Fixes land here ahead of tagged releases. |

The maintainer publishes the support end date for each supported stable line
when that line first ships.

## Reporting a vulnerability

Please do not open a public issue. Use GitHub's private vulnerability reporting
("Report a vulnerability" on the Security tab of `qiick-io/laravel-api-keys`).
We aim to acknowledge reports within 72 hours.

This package is an authentication boundary. Reports about token hashing and
comparison, scope fail-closed behaviour, IP allowlist bypass, token redaction
leaks, rate-limit or failed-attempt limiter bypasses, or grace/revoke invariants
are treated as critical.

## Security updates

Security fixes ship free of charge as separate patch releases on supported
stable lines. Each published security advisory carries a CVE ID assigned
before publication, and each patch has a `Security` entry in the changelog.
Watch this repository for releases and security advisories, or use Dependabot
alerts for projects that install the package with Composer.

## Trusted release path

Tagged releases are cut from `main` with GitHub attestations / build provenance
where available. Packagist publish happens only after the maintainer’s explicit go. Never
trust an untagged `develop` commit as a production dependency.
