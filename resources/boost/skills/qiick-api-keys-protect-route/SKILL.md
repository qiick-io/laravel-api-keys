---
name: qiick-api-keys-protect-route
description: Protect an API route with an API key with Qiick Laravel API Keys.
---

# Protect an API route with an API key

1. Inject `\Qiick\ApiKeys\ApiKeyAuthenticationService` and `\Qiick\ApiKeys\Http\BearerTokenService` into product authentication middleware.
2. Resolve the organisation UUID from verified route context. On an organisation-scoped route without an organisation parameter, use the stored credential binding as described in the [credential perimeter contract](https://github.com/qiick-io/laravel-api-keys/blob/develop/docs/reference-schema.md#credential-perimeter). Build the context with `\Qiick\ApiKeys\Http\KeyContextService::fromRequest($request, organisationId: $organisationUuid)` and choose the required atom in code, such as `new \Qiick\ApiKeys\ScopeData('items', 'read')`.
3. Call `$authenticator->authenticate($bearerTokenService->fromRequest($request) ?? '', $context, $requiredScope)`. Render the package rejection using the documented status and challenge. Apply the live credential perimeter to the protected queries.
4. Test a valid credential, a missing bearer token (401), and credentials with insufficient scope or a different organisation. On a route without an organisation parameter, test that a client header cannot switch the key's organisation and that a key without an organisation binding is refused. Ensure refusals never disclose the token.
