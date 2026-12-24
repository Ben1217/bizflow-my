<?php

namespace App\Http\Controllers;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $services = [
            'mysql' => $this->answers(fn () => DB::connection('mysql')->select('select 1')),
            'redis' => $this->answers(fn () => Redis::connection()->command('ping')),
        ];

        $healthy = ! in_array(false, $services, true);

        return response()->json(
            ['status' => $healthy ? 'ok' : 'error', 'services' => $services],
            $healthy ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE,
        );
    }

    private function answers(Closure $check): bool
    {
        try {
            $check();

            return true;
        } catch (Throwable $exception) {
            // The reason goes to the log only, so the response never exposes hosts or credentials.
            report($exception);

            return false;
        }
    }
}
