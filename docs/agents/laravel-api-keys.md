# Laravel API Keys repository rules

Read before changing token issue or verification, scopes, quotas, expiry notices, audit integration or mutation checks.

- Follow the binding package design and the core-hardening overlay linked from the [README](../../README.md). Read the [public API](../public-api.md), [security checklist](../security-checklist.md) and [threat model](../security.md) for affected contracts.
- Keep the package contract-only. Products own models, migrations, permissions, scope enums, tenancy and middleware. The [reference schema](../reference-schema.md) defines the product-side storage contract.
- Run the security-critical mutation checks described in [CONTRIBUTING.md](../../CONTRIBUTING.md). CI uses `bash scripts/mutate-per-class.sh` and gates each class at 95%.
