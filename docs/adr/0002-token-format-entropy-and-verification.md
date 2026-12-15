# 0002 Token format, entropy and verification

## Status

Accepted

## Date

2026-11-19

## Context

Products needed one wire format operators and clients can recognise, with enough entropy that a fast digest is safe, and with rotation that does not break in-flight callers.

## Decision

Tokens follow `<product>_<live|test>_<id><secret>` with at least 160 bits of CSPRNG secret material. Verification hashes the full token, compares with `hash_equals`, and accepts a previous digest only inside the rotation grace window. Prefix lookup finds candidate rows; comparison never short-circuits on length mismatch without a dummy compare.

## Alternatives considered

- Hash only the secret segment: rejected; the full token is what clients present.
- Slow password KDFs for every request: rejected for these high-entropy secrets; a fast unkeyed digest is enough when entropy is high.

## Consequences

Products set `API_KEYS_PRODUCT_PREFIX` and keep environment markers in the public prefix. Legacy product formats, when still accepted, are documented in that product's upgrade notes and exercised with real fixtures.

## Links

- Related: [0003 Self-describing key digests](0003-self-describing-key-digests.md)
