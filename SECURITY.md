# Security Policy

## Supported versions

| Version | Security fixes | Supported until |
| --- | --- | --- |
| `1.x` (first supported stable line) | Yes, as a patch release (from `1.0.0`) | 6 months after the next major version ships |
| Latest `1.0.0` release candidate | Fixed in the next pre-release (not a supported line) | none |
| `0.x` (`0.1.0`, `0.2.0` and the betas), superseded candidates, `develop` | No: upgrade to the latest tagged release | ended |

> **Maintainer note.** When a new major ships, add a row for the previous one with "Yes, security fixes only" and its end date (YYYY-MM-DD).

One major line supports several Laravel versions for as long as that is easy:
today Laravel 12 and 13. Laravel 14 is added in a minor release when it ships.
When keeping the oldest Laravel version becomes a burden, a new major version
requires a newer one. There are never two full lines.

The current major version gets every fix. When the next one ships, the
previous major version gets security fixes only, for 6 months and never past
the end of
[security support](https://laravel.com/docs/releases#support-policy) of the
newest Laravel version it supports. The table then gives that end as a
calendar date, which is never moved to an earlier day.

`0.1.0` and `0.2.0` are no longer supported and receive no fixes.

## Reporting a vulnerability

Please do not open a public issue. Use GitHub's private vulnerability reporting
("Report a vulnerability" on the Security tab of `qiick-io/laravel-api-keys`).
We aim to acknowledge reports within 72 hours.

This package is an authentication boundary. Reports about token hashing and
comparison, scope fail-closed behaviour, IP allowlist bypass, token redaction
leaks, rate-limit or failed-attempt limiter bypasses, or grace/revoke invariants
are treated as critical.

## Security updates

A fix ships free of charge as a separate security release: a patch on every
supported line, never bundled with new features, with a `Security` entry in
the changelog. During the 1.0 prerelease period, fixes ship in a new release
candidate. Every fix is published in a GitHub security advisory with a CVE ID,
requested from GitHub before the advisory is published, so the GitHub Advisory
Database, Dependabot and `composer audit` tell operators. The three advisories
published during the release candidates have no CVE ID yet: CVE IDs are
requested for them and added once assigned. Watch this
repository's releases and security advisories to hear of a fix the day it
ships.

Every release attaches a CycloneDX SBOM and a source archive with build
provenance, verifiable with `gh attestation verify`.

## Trusted release path

Tagged releases are cut from `main` with GitHub attestations / build provenance
where available. Packagist publish happens only after the maintainer’s explicit go. Never
trust an untagged `develop` commit as a production dependency.
