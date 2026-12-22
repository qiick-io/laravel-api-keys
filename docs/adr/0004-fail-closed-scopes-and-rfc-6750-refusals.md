# 0004 Fail-closed scopes and RFC 6750 refusals

## Status

Accepted

## Date

2026-11-19

## Context

Products answered the same API-key failures with different status codes and bodies, which broke shared clients and hid real authorization bugs.

## Decision

Scope sets fail closed on empty or unknown entries. Wire refusals follow one contract: `401 invalid_token` with `WWW-Authenticate: Bearer error="invalid_token"`; `403 insufficient_scope` with the required scope. The authenticator also uses the generic `401 invalid_token` when no candidate passes the IP allowlist. Activity written under a key carries `api_key_id`.

## Alternatives considered

- Product-specific error shapes: rejected; clients and audits need one vocabulary.
- Soft-ignore unknown scopes: rejected; that silently widens access.

## Consequences

Products map their scope enums through `ScopeVocabularyContract` and must not invent parallel refusal formats on API-key surfaces.

## Links

- Fleet: [Security and release defaults](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0010-security-and-release-defaults.md)
