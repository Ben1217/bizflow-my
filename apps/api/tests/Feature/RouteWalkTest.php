<?php

use Illuminate\Support\Str;

// Every other API route must reject guests. Add a route here only when it is public on purpose.
const PUBLIC_API_ROUTES = [
    'GET api/health', 'POST api/auth/login', 'POST api/auth/forgot-password', 'POST api/auth/reset-password',
];

test('every API route rejects guests unless it is listed as public', function () {
    $protectedRoutes = collect(apiRoutes())->except(PUBLIC_API_ROUTES);

    $openRoutes = $protectedRoutes->reject(function (array $route): bool {
        $url = preg_replace('/\{[^}]+\}/', strtolower((string) Str::ulid()), $route['uri']);

        // No JSON header, because a guest opening the address in a browser must be rejected too.
        return $this->call($route['method'], "/{$url}")->status() === 401;
    });

    expect($protectedRoutes)->not->toBeEmpty()
        ->and($openRoutes->keys()->all())->toBe([]);
});

test('the public list only names routes that exist', function () {
    expect(array_diff(PUBLIC_API_ROUTES, array_keys(apiRoutes())))->toBe([]);
});
