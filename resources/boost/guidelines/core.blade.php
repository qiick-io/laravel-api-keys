## Qiick Laravel API Keys

API key token issuance, authentication, rotation, scope checks and quotas with product-owned persistence. Require `qiick/laravel-api-keys` at the exact release tag, publish `api-keys-config`, set `API_KEYS_PRODUCT_PREFIX`, and copy the product-owned create-table stub. Run `php artisan api-keys:check` after migrating.

- Implement the product record and bind `Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract`, `KeyAuthorizerContract` and `ScopeVocabularyContract`.
- Keep bearer tokens out of logs, errors and serialization. Store digests and keep current and grace prefixes searchable in the repository.
- Resolve an organisation by verified route context. Keep the live Access perimeter for a bound credential and apply it to the protected SQL query.
- Use the package authentication service and rejection mapping to preserve fail-closed scope checks, throttling and RFC 6750 responses.
