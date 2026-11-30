<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Qiick\ApiKeys\Enums\KeyRejectionCodeEnum;
use Qiick\ApiKeys\Exceptions\ApiKeyRejectionException;

mutates(ApiKeyRejectionException::class);
mutates(KeyRejectionCodeEnum::class);

it('renders invalid_token as 401 with RFC 6750 WWW-Authenticate (A11)', function (): void {
    $rejection = ApiKeyRejectionException::invalidToken();
    $response = $rejection->render();

    expect($rejection->getStatusCode())->toBe(401)
        ->and($rejection->errorCode())->toBe('invalid_token')
        ->and($response->headers->get('WWW-Authenticate'))->toBe('Bearer error="invalid_token"')
        ->and($response->getData(true))->toBe([
            'message' => 'The API key is not valid.',
            'error' => 'invalid_token',
        ]);
});

it('keeps the JSON error and advertises configured metadata in a missing-token challenge', function (): void {
    $url = 'https://api.example.com/.well-known/oauth-protected-resource';
    ApiKeyRejectionException::setResourceMetadataUrl($url);

    $response = ApiKeyRejectionException::missingToken()->render();

    expect($response->getStatusCode())->toBe(401)
        ->and($response->headers->get('WWW-Authenticate'))->toBe('Bearer realm="api-keys", resource_metadata="'.$url.'"')
        ->and($response->getData(true))->toBe([
            'message' => 'The API key is not valid.',
            'error' => 'invalid_token',
        ]);
});

it('renders insufficient_scope with scope in body and challenge (A11)', function (): void {
    $rejection = ApiKeyRejectionException::insufficientScope('items:write');
    $response = $rejection->render();

    expect($rejection->getStatusCode())->toBe(403)
        ->and($rejection->errorCode())->toBe('insufficient_scope')
        ->and($response->headers->get('WWW-Authenticate'))
        ->toBe('Bearer error="insufficient_scope", scope="items:write"')
        ->and($response->getData(true))->toBe([
            'message' => 'The API key lacks the items:write scope.',
            'error' => 'insufficient_scope',
            'scope' => 'items:write',
        ]);
});

it('renders noUsableScopes as insufficient_scope without a scope field', function (): void {
    $rejection = ApiKeyRejectionException::noUsableScopes();
    $response = $rejection->render();

    expect($rejection->getStatusCode())->toBe(403)
        ->and($rejection->errorCode())->toBe('insufficient_scope')
        ->and($response->headers->get('WWW-Authenticate'))->toBe('Bearer error="insufficient_scope"')
        ->and($response->getData(true))->toBe([
            'message' => 'The API key holds no scopes.',
            'error' => 'insufficient_scope',
        ]);
});

it('renders ip_not_allowed without WWW-Authenticate (A10)', function (): void {
    $rejection = ApiKeyRejectionException::ipNotAllowed();
    $response = $rejection->render();

    expect($rejection->getStatusCode())->toBe(403)
        ->and($rejection->errorCode())->toBe('ip_not_allowed')
        ->and($response->headers->get('WWW-Authenticate'))->toBeNull()
        ->and($response->getData(true))->toBe([
            'message' => 'API key is not allowed from this IP address.',
            'error' => 'ip_not_allowed',
        ]);
});

it('renders request_not_allowed without WWW-Authenticate (Q3)', function (): void {
    $rejection = ApiKeyRejectionException::requestNotAllowed();
    $response = $rejection->render();

    expect($rejection->getStatusCode())->toBe(403)
        ->and($rejection->errorCode())->toBe('request_not_allowed')
        ->and($response->headers->get('WWW-Authenticate'))->toBeNull()
        ->and($response->getData(true))->toBe([
            'message' => 'API key is not allowed for this request.',
            'error' => 'request_not_allowed',
        ]);
});

it('renders rateLimited as 429 with Retry-After and optional X-RateLimit headers', function (): void {
    $rejection = ApiKeyRejectionException::rateLimited(42, 60, 0, 42);
    $response = $rejection->render();

    expect($rejection->getStatusCode())->toBe(429)
        ->and($rejection->errorCode())->toBe('too_many_requests')
        ->and($response->headers->get('Retry-After'))->toBe('42')
        ->and($response->headers->get('X-RateLimit-Limit'))->toBe('60')
        ->and($response->headers->get('X-RateLimit-Remaining'))->toBe('0')
        ->and($response->headers->get('X-RateLimit-Reset'))->toBe('42')
        // Products that copy getHeaders() onto their own response (PSR-7, Octane) get strings.
        ->and($rejection->getHeaders())->toBe([
            'Retry-After' => '42',
            'X-RateLimit-Limit' => '60',
            'X-RateLimit-Remaining' => '0',
            'X-RateLimit-Reset' => '42',
        ])
        ->and($response->getData(true))->toBe([
            'message' => 'Too many requests.',
            'error' => 'too_many_requests',
        ]);
});

it('never embeds a presented token in messages, render, or debug info (A14)', function (): void {
    $secret = 'tst_live_abcdefghABCDEFGHIJKLMNOPQRSTUVWX123456';

    $paths = [
        ApiKeyRejectionException::invalidToken(),
        ApiKeyRejectionException::invalidToken('The API key has been revoked.'),
        ApiKeyRejectionException::insufficientScope('items:read'),
        ApiKeyRejectionException::noUsableScopes(),
        ApiKeyRejectionException::ipNotAllowed(),
        ApiKeyRejectionException::rateLimited(1),
    ];

    foreach ($paths as $rejection) {
        $rendered = json_encode($rejection->render()->getData(true), JSON_THROW_ON_ERROR);
        $debug = json_encode($rejection->__debugInfo(), JSON_THROW_ON_ERROR);

        expect($rejection->getMessage())->not->toContain($secret)
            ->and($rendered)->not->toContain($secret)
            ->and($debug)->not->toContain($secret)
            ->and($debug)->not->toContain('Authorization');
    }
});

it('exposes KeyRejectionCodeEnum values used by the fleet contract', function (): void {
    expect(KeyRejectionCodeEnum::InvalidToken->value)->toBe('invalid_token')
        ->and(KeyRejectionCodeEnum::InsufficientScope->value)->toBe('insufficient_scope')
        ->and(KeyRejectionCodeEnum::IpNotAllowed->value)->toBe('ip_not_allowed')
        ->and(KeyRejectionCodeEnum::RateLimitExceeded->value)->toBe('too_many_requests');
});

it('redacts debug info to status, error, message and scope only', function (): void {
    $withScope = ApiKeyRejectionException::insufficientScope('items:read')->__debugInfo();
    $without = ApiKeyRejectionException::ipNotAllowed()->__debugInfo();

    expect($withScope)->toBe([
        'status' => 403,
        'error' => 'insufficient_scope',
        'message' => 'The API key lacks the items:read scope.',
        'scope' => 'items:read',
    ])->and($without)->toBe([
        'status' => 403,
        'error' => 'ip_not_allowed',
        'message' => 'API key is not allowed from this IP address.',
        'scope' => null,
    ]);
});

it('translates messages via the translator hook but never the error code', function (): void {
    ApiKeyRejectionException::setTranslator(static function (string $key, array $replace): string {
        return match ($key) {
            'api_keys.invalid_token' => 'Chiave non valida.',
            'api_keys.insufficient_scope' => 'Manca lo scope :scope.',
            'api_keys.too_many_requests' => 'Troppe richieste.',
            default => $key,
        };
    });

    try {
        $invalid = ApiKeyRejectionException::invalidToken();
        $scope = ApiKeyRejectionException::insufficientScope('items:read');

        expect($invalid->getMessage())->toBe('Chiave non valida.')
            ->and($invalid->errorCode())->toBe('invalid_token')
            ->and($scope->getMessage())->toBe('Manca lo scope items:read.')
            ->and($scope->errorCode())->toBe('insufficient_scope')
            ->and($scope->render()->getData(true)['error'])->toBe('insufficient_scope')
            // The key carries the F11 code name, like the other refusals.
            ->and(ApiKeyRejectionException::rateLimited(1)->getMessage())->toBe('Troppe richieste.');
    } finally {
        ApiKeyRejectionException::setTranslator(null);
    }
});

afterEach(function (): void {
    ApiKeyRejectionException::setResourceMetadataUrl(null);
});

it('names the required scope when the key holds no usable scopes', function (): void {
    $response = ApiKeyRejectionException::noUsableScopes('items:read')->render();

    expect($response->getStatusCode())->toBe(403)
        ->and($response->headers->get('WWW-Authenticate'))->toBe('Bearer error="insufficient_scope", scope="items:read"')
        ->and($response->getData(true))->toBe([
            'message' => 'The API key holds no scopes.',
            'error' => 'insufficient_scope',
            'scope' => 'items:read',
        ]);
});

it('adds resource_metadata to the invalid_token and insufficient_scope challenges once configured', function (): void {
    $url = 'https://api.example.com/.well-known/oauth-protected-resource';
    ApiKeyRejectionException::setResourceMetadataUrl($url);

    expect(ApiKeyRejectionException::invalidToken()->render()->headers->get('WWW-Authenticate'))
        ->toBe('Bearer error="invalid_token", resource_metadata="'.$url.'"')
        ->and(ApiKeyRejectionException::insufficientScope('items:write')->render()->headers->get('WWW-Authenticate'))
        ->toBe('Bearer error="insufficient_scope", scope="items:write", resource_metadata="'.$url.'"')
        ->and(ApiKeyRejectionException::noUsableScopes('items:read')->render()->headers->get('WWW-Authenticate'))
        ->toBe('Bearer error="insufficient_scope", scope="items:read", resource_metadata="'.$url.'"')
        ->and(ApiKeyRejectionException::noUsableScopes()->render()->headers->get('WWW-Authenticate'))
        ->toBe('Bearer error="insufficient_scope", resource_metadata="'.$url.'"')
        ->and(ApiKeyRejectionException::ipNotAllowed()->render()->headers->get('WWW-Authenticate'))->toBeNull();

    ApiKeyRejectionException::setResourceMetadataUrl(null);

    expect(ApiKeyRejectionException::invalidToken()->render()->headers->get('WWW-Authenticate'))->toBe('Bearer error="invalid_token"');
});

it('refuses a resource metadata URL that is not an absolute https URL safe in a header', function (string $url): void {
    expect(fn () => ApiKeyRejectionException::setResourceMetadataUrl($url))
        ->toThrow(InvalidArgumentException::class, 'The resource metadata URL must be an absolute https URL.');
})->with([
    'http' => ['http://api.example.com/.well-known/oauth-protected-resource'],
    'relative' => ['/.well-known/oauth-protected-resource'],
    'quote' => ['https://api.example.com/"x'],
    'backslash' => ['https://api.example.com/\\x'],
    'new line' => ["https://api.example.com/\nx"],
    'empty' => [''],
]);

it('refuses a scope that could break out of the WWW-Authenticate header', function (string $scope): void {
    expect(fn () => ApiKeyRejectionException::insufficientScope($scope))
        ->toThrow(InvalidArgumentException::class, 'The required scope must be a scope atom such as items:read.')
        ->and(fn () => ApiKeyRejectionException::noUsableScopes($scope))
        ->toThrow(InvalidArgumentException::class, 'The required scope must be a scope atom such as items:read.');
})->with([
    'quote' => ['items:read", error="invalid_token'],
    'CRLF' => ["items:read\r\nSet-Cookie: session=x"],
    'backslash' => ['items:read\\'],
    'empty' => [''],
    'not a scope atom' => ['Items:Read'],
]);

it('keeps the challenge settings in the application, so a new application starts without them', function (): void {
    $application = Container::getInstance();
    ApiKeyRejectionException::setResourceMetadataUrl('https://api.example.com/.well-known/oauth-protected-resource');
    ApiKeyRejectionException::setTranslator(static fn (string $key, array $replace): string => 'translated');

    // The next Octane request or queue job runs in another container.
    Container::setInstance(new Container);

    try {
        $response = ApiKeyRejectionException::invalidToken()->render();

        expect($response->headers->get('WWW-Authenticate'))->toBe('Bearer error="invalid_token"')
            ->and($response->getData(true)['message'])->toBe('The API key is not valid.');
    } finally {
        Container::setInstance($application);
        ApiKeyRejectionException::setTranslator(null);
    }
});
