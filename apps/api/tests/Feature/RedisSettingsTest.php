<?php

use Illuminate\Foundation\Console\ServeCommand;

test('Redis has a second to connect and to answer, also for Horizon', function (string $connection) {
    expect(config("database.redis.{$connection}"))->toMatchArray(['timeout' => 1.0, 'read_timeout' => 1.0]);
})->with(['default', 'cache', 'horizon']);

test('a worker never waits for a job inside Redis, which would run into that limit', function () {
    expect(config('queue.connections.redis.block_for'))->toBeNull();
});

test('the web server of the dev site gets the name of Redis that compose.yaml sets', function () {
    expect(ServeCommand::$passthroughVariables)->toContain('REDIS_HOST');
});
