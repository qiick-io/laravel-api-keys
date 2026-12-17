# 0007 Standard personal-data eraser shape

## Status

Accepted

## Date

2026-11-24

## Context

Packages held personal data with different erase entry points. Products need one orchestration shape without a new mega-package.

## Decision

This package ships `ApiKeysEraser` with the fleet eraser signature and report shape: revoke keys owned by principals in the supplied public ids (reason `owner`), clear last-used and actor fields that point at the person, and report cache limiter entries as TTL-bound. Rows stay because owner foreign keys are restrict; erasure always anonymises rather than deleting key history required for evidence.

## Alternatives considered

- A shared eraser interface package: deferred; identical method shape plus conformance is enough for 1.0.
- Cascade-delete keys on user delete only: rejected; orchestration must be explicit and resumable across packages.

## Consequences

Products call the eraser from their erasure orchestrator after collecting principal and key public ids. No personal data appears in reports, logs or exception messages.

## Links

- Fleet: [Shared packages](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0007-shared-packages-cross-cutting.md)
- Fleet: [Security and release defaults](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0010-security-and-release-defaults.md)
