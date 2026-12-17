# 0003 Self-describing key digests

## Status

Accepted

## Date

2026-12-01

## Context

A single hard-coded digest algorithm would force a breaking migration the day a stronger algorithm is needed. Mixed grace windows can also hold two formats at once during rotation.

## Decision

New digests store algorithm and format version in-band as `$algorithm$v=1$<lowercase hex>`. Bare 64-character lowercase hex still verifies as SHA-256 for legacy rows. Unknown tags fail closed after a dummy compare. SHA-256 remains the default; SHA-384 and SHA-512 may be enabled for issuance in a minor once every reader understands the tag. Digest columns are `string(255)`.

## Alternatives considered

- Algorithm column only, untagged digest: rejected; a grace slot would lose the algorithm of the previous digest.
- Support every encoding readers might guess: rejected; unknown formats must never verify.

## Consequences

Roll out readers before writers when adding a tag. Existing rows keep their digest until the next rotation moves a tagged value into the grace slot.

## Links

- Related: [0002 Token format, entropy and verification](0002-token-format-entropy-and-verification.md)
