<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

test('reports ok when MySQL and Redis answer', function () {
    $this->getJson('/api/health')
        ->assertOk()
        ->assertExactJson([
            'status' => 'ok',
            'services' => ['mysql' => true, 'redis' => true],
        ]);
});

test('reports an error when MySQL does not answer', function () {
    DB::shouldReceive('connection')->with('mysql')->andThrow(new RuntimeException('secret-host refused'));

    $this->getJson('/api/health')
        ->assertServiceUnavailable()
        ->assertExactJson([
            'status' => 'error',
            'services' => ['mysql' => false, 'redis' => true],
        ]);
});

test('reports an error when Redis does not answer', function () {
    Redis::shouldReceive('connection')->andThrow(new RuntimeException('secret-host refused'));

    $this->getJson('/api/health')
        ->assertServiceUnavailable()
        ->assertExactJson([
            'status' => 'error',
            'services' => ['mysql' => true, 'redis' => false],
        ]);
});
