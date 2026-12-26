<?php

/*
 * Sends one request through the whole application, in a process and with a database connection of its own.
 * SimultaneousRequests starts it. The first argument is the request as JSON, and the answer is printed as JSON.
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\SimultaneousRequests;

require __DIR__.'/../../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

// These requests are really saved, so they must never reach the development database.
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== SimultaneousRequests::DATABASE) {
    fwrite(STDERR, 'This only runs on the test database.');
    exit(1);
}

$jobs = [];
Event::listen(function (JobProcessed $event) use (&$jobs): void {
    $jobs[] = $event->job->resolveName();
});

['method' => $method, 'uri' => $uri, 'body' => $body, 'headers' => $headers] = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$request = Request::create($uri, $method, content: json_encode($body, JSON_THROW_ON_ERROR));
$request->headers->add(['Content-Type' => 'application/json', 'Accept' => 'application/json', ...$headers]);

$response = $kernel->handle($request);
$kernel->terminate($request, $response);

echo json_encode([
    'status' => $response->getStatusCode(),
    'body' => json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR),
    'jobs' => $jobs,
], JSON_THROW_ON_ERROR);
