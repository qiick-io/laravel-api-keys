## Qiick Laravel API Keys

API key token issuance, authentication, rotation, scope checks and quotas with product-owned persistence. Require `qiick/laravel-api-keys` at the exact release tag, publish `api-keys-config`, set `API_KEYS_PRODUCT_PREFIX`, and copy the product-owned create-table stub. Run `php artisan api-keys:check` after migrating.

- Implement the product record and bind `Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract`, `KeyAuthorizerContract` and `ScopeVocabularyContract`.
- Keep bearer tokens out of logs, errors and serialization. Store digests and keep current and grace prefixes searchable in the repository.
- Resolve the immutable lowercase organisation UUID from verified route context, or derive it from the stored key binding when the route has no organisation parameter. Authenticate every lookup outcome. After success, require the authenticated record's `organisationId()` to be non-null and equal to the UUID used for protected queries. Refuse installation keys on organisation-scoped routes and apply the live Access perimeter to protected SQL. [Credential perimeter contract](https://github.com/qiick-io/laravel-api-keys/blob/develop/docs/reference-schema.md#credential-perimeter)
- Use the package authentication service and rejection mapping to preserve fail-closed scope checks, throttling and RFC 6750 responses.
