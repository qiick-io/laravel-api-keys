---
name: qiick-api-keys-protect-route
description: Protect an API route with an API key with Qiick Laravel API Keys.
---

# Protect an API route with an API key

1. Inject `\Qiick\ApiKeys\ApiKeyAuthenticationService` and `\Qiick\ApiKeys\Http\BearerTokenService` into product authentication middleware.
2. Resolve the immutable lowercase organisation UUID from verified route context. On an organisation-scoped route without an organisation parameter, derive it from the stored credential binding as described in the [credential perimeter contract](https://github.com/qiick-io/laravel-api-keys/blob/develop/docs/reference-schema.md#credential-perimeter). Build the context with `\Qiick\ApiKeys\Http\KeyContextService::fromRequest($request, organisationId: $organisationUuid)`, using `null` when no UUID was resolved for authentication. Choose the required atom in code, such as `new \Qiick\ApiKeys\ScopeData('items', 'read')`.
3. Call `$authenticator->authenticate($bearerTokenService->fromRequest($request) ?? '', $context, $requiredScope)` for every lookup outcome. After success on an organisation-scoped route, require `$result->record->organisationId()` to be non-null and equal to the UUID used for the protected queries. Use the generic invalid-token rejection for a missing or mismatched binding. Render the package rejection using the documented status and challenge, and apply the live credential perimeter to the protected queries.
4. Test a valid credential, a missing bearer token (401), and credentials with insufficient scope or a different organisation. Test that an installation key with `organisation_id = NULL` and a valid ceiling is refused on an organisation-scoped route. On a route without an organisation parameter, test that a lookup miss counts toward failed attempts and a client header cannot switch the key's organisation. If the product accepts a shared legacy prefix, test that the matching digest determines the organisation. Ensure refusals never disclose the token.
