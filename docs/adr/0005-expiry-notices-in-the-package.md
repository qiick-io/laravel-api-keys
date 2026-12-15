# 0005 Expiry notices belong in this package

## Status

Accepted

## Date

2026-11-22

## Context

Expiry mail and claim tokens are part of key lifecycle, but products were inventing their own notice flows beside the shared verifier.

## Decision

Expiry notice scheduling and claim handling live in `qiick/laravel-api-keys` (`api-keys:notify-expiring` and the related contracts). Products bind `ExpiryRecipientResolverContract` and own the mail templates and delivery channel.

## Alternatives considered

- Leave notices entirely to each product: rejected; the claim token and grace fields are package schema concerns.
- Put notices in the audit package: rejected; audit records evidence, it does not drive key lifecycle.

## Consequences

Adopting products get one notice command and one claim shape. Authorization and activity-log placement stay outside this package.

## Links

- Related: [0001 Contract-only API key mechanics](0001-contract-only-api-key-mechanics.md)
