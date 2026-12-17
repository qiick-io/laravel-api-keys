# 0006 Product owns the table; package ships a stub

## Status

Accepted

## Date

2026-11-22

## Context

API keys sit next to product principals, organisations and permissions. A package-owned `api_keys` migration would freeze tenancy choices the products do not share.

## Decision

The package publishes a create-table migration stub and a reference schema. Each product copies the stub into its own `database/migrations` and owns the table. Until the package's first stable release, schema changes edit that stub; after stable, only additive migrations. Package create migrations that other packages do own follow the same pre-stable edit rule ([fleet ADR 0006](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0006-core-hardening-and-migrations-freeze.md)).

## Alternatives considered

- Package-loaded migrations for `api_keys`: rejected; owner and organisation foreign keys are product domain.
- Infinite forward-only betas: rejected; disposable betas should fold into `create_` until 1.0.0.

## Consequences

`api-keys:check` verifies the live product schema against the reference. Externa's released shape stays compatible through additive adoption where required.

## Links

- Fleet: [Migrations freeze](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0006-core-hardening-and-migrations-freeze.md)
