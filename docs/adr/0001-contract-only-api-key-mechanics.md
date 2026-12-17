# 0001 Contract-only API key mechanics

## Status

Accepted

## Date

2026-11-19

## Context

Products issued API keys with the same hashing, rotation and refusal patterns, but each kept its own copy. Those copies drifted, including inconsistent refusals and scope checks. SSO already used a shared package for the same reason.

## Decision

`qiick/laravel-api-keys` holds contract-only mechanics: issue, parse, verify, scopes, IP allowlist, rotation grace, usage throttle helpers, RFC 6750 refusals and audit attribution helpers. Products own Eloquent models, migrations, permissions, scope enums, tenancy and HTTP middleware. The package does not register request middleware.

## Alternatives considered

- Copy helpers into each product: rejected; security fixes already proved they would land repeatedly.
- Ship models and migrations in the package: rejected; tenancy and permission models differ per product.

## Consequences

Products implement the published contracts (`ApiKeyRecordContract`, repository, authorizer, scope vocabulary) and bind them in the app container. A behaviour gap that no contract covers is a package change, not a local fork.

## Links

- Fleet: [Shared packages](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0007-shared-packages-cross-cutting.md)
- Package: [qiick-io/laravel-api-keys](https://github.com/qiick-io/laravel-api-keys)
