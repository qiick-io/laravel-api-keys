---
name: qiick-api-keys-protect-route
description: Protect an API route with an API key with Qiick Laravel API Keys.
---

# Protect an API route with an API key

1. Inject `\Qiick\ApiKeys\ApiKeyAuthenticationService` and `\Qiick\ApiKeys\Http\BearerTokenService` into product authentication middleware.
2. Build a context with `\Qiick\ApiKeys\Http\KeyContextService::fromRequest($request, organisationId: $organisationUuid)` from an authorised route boundary. Choose the required atom in code, such as `new \Qiick\ApiKeys\ScopeData('items', 'read')`, using a resource in the product vocabulary.
3. Call `$authenticator->authenticate($bearerTokenService->fromRequest($request) ?? '', $context, $requiredScope)`. Render the package rejection using the documented status and challenge. Apply the live credential perimeter to the protected queries.
4. Test a valid credential, a missing bearer token (401), and credentials with insufficient scope or a different organisation. Ensure refusals never disclose the token.
