# Laravel API Keys repository rules

Read before changing token issue or verification, scopes, quotas, expiry notices, audit integration or mutation checks.

- Read the [README](../../README.md), [public API](../public-api.md), [security checklist](../security-checklist.md) and [security design](../security.md) for affected contracts.
- Keep the package contract-only. Products own models, migrations, permissions, scope enums, tenancy and middleware. The [reference schema](../reference-schema.md) defines the product-side storage contract.
- Run the security-critical mutation checks described in [CONTRIBUTING.md](../../CONTRIBUTING.md). CI uses `bash scripts/mutate-per-class.sh` and gates each class at 95%.
