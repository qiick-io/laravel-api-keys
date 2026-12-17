# Security Policy

## Supported versions

| Version | Security fixes | Supported until |
| --- | --- | --- |
| `1.x` (first supported stable line) | From `1.0.0`: as a patch release | set at 1.0.0 release |
| Latest `1.0.0` release candidate (now `1.0.0-rc.2`) | Fixed in the next pre-release (not a supported line) | none |
| `0.x` (`0.1.0`, `0.2.0` and the betas), superseded candidates, `develop` | No: upgrade to the latest tagged release | ended |

The end date of a major line is set when it ships and never shortened (Cyber
Resilience Act Art. 13(8)). `1.x` is the first supported stable line: its end
date is published here with the `1.0.0` release. `0.1.0` and `0.2.0` are no
longer supported and receive no fixes.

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
Database, Dependabot and `composer audit` tell operators. Watch this
repository's releases and security advisories to hear of a fix the day it
ships.

Every release attaches a CycloneDX SBOM and a source archive with build
provenance, verifiable with `gh attestation verify`.

## Trusted release path

Tagged releases are cut from `main` with GitHub attestations / build provenance
where available. Packagist publish happens only after the maintainer’s explicit go. Never
trust an untagged `develop` commit as a production dependency.
