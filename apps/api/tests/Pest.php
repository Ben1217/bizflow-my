<?php

use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

/**
 * @return array<string, array{method: string, uri: string}>
 */
function apiRoutes(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RegisteredRoute $route): bool => Str::startsWith($route->uri(), 'api/'))
        ->flatMap(fn (RegisteredRoute $route): array => collect($route->methods())
            ->reject(fn (string $method): bool => $method === 'HEAD')
            ->mapWithKeys(fn (string $method): array => [
                "{$method} {$route->uri()}" => ['method' => $method, 'uri' => $route->uri()],
            ])
            ->all())
        ->all();
}
