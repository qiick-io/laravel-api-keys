# Architecture Decision Records

Package-specific architecture decisions for `qiick/laravel-api-keys`. Fleet-wide decisions (shared packages, migrations freeze, conventions, security defaults) live once in [`qiick-io/app-ui` `docs/adr/`](https://github.com/qiick-io/app-ui/tree/develop/docs/adr) and are linked from here when useful, not copied.

Format: [MADR-light](https://github.com/adr/madr/blob/main/docs/madr-light/template.md).

## Index

| # | Title | Date | Status |
|---|-------|------|--------|
| 0001 | Contract-only API key mechanics | 2026-11-19 | Accepted |
| 0002 | Token format, entropy and verification | 2026-11-19 | Accepted |
| 0003 | Self-describing key digests | 2026-12-01 | Accepted |
| 0004 | Fail-closed scopes and RFC 6750 refusals | 2026-11-19 | Accepted |
| 0005 | Expiry notices belong in this package | 2026-11-22 | Accepted |
| 0006 | Product owns the table; package ships a stub | 2026-11-22 | Accepted |
| 0007 | Standard personal-data eraser shape | 2026-11-24 | Accepted |
| 0008 | Ship Laravel Boost guidance in the package | 2026-12-16 | Accepted |

## Fleet decisions this package implements

- [Shared packages for cross-cutting concerns](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0007-shared-packages-cross-cutting.md)
- [Core hardening and migrations freeze](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0006-core-hardening-and-migrations-freeze.md)
- [Security and release defaults](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0010-security-and-release-defaults.md)

## How to add a new ADR

1. Add `NNNN-kebab-title.md` with the next number.
2. Use Status, Date, Context, Decision, Alternatives considered, Consequences, Links.
3. Keep the record to one screen; link fleet ADRs in app-ui instead of restating them.
4. Update this index.
