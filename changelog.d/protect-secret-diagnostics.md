### Security

- Redact host records in authentication and rotation stack frames. Native PHP serialization now refuses authentication results and API key record and repository test doubles. Their native debug and JSON output omit credential state.
- Redact credential state in Laravel's `dump()` and in Symfony VarDumper's default cloners after package registration.
