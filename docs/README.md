# Docs

`qiick/laravel-api-keys` provides contract-only API key mechanics for qiick
Laravel products: token issue/parse/verify, fail-closed scopes, IP allowlist,
RFC 6750 refusals in the fleet error format, rotation grace, usage throttle and
audit `api_key_id`.

## Tutorials

- [Installation and quick start](../README.md) — install the package, bind the
  product's models and resolvers, and verify with `php artisan api-keys:check`.

## How-to guides

- [Security](security.md) — harden an API-key deployment.
- [Security checklist](security-checklist.md) — deployment hardening steps.

## Reference

- [Public API](public-api.md) — the `@api` surface and the deprecation policy.
- [Reference schema](reference-schema.md) — the package tables and columns.
- [Error codes](error-codes.md) — the fleet error format used by the package.
- [Dependencies](dependencies.md) — the `composer.json` require tree.

## Explanation

- [Design decisions](decisions/) — dated decisions about scope and the 1.0 gaps.
