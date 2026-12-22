<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use MongoDB\Laravel\Connection;
use Throwable;

/**
 * Readiness for monitors and load balancers: MongoDB, Redis and the queue. `/up` stays the liveness probe (the
 * process answers); this one says whether the app can do its work. Public, so it shows no error details.
 */
class HealthController extends Controller
{
    /** A job waiting longer than this means no worker is taking jobs. */
    public const QUEUE_STALLED_AFTER_SECONDS = 300;

    public function __invoke(): JsonResponse
    {
        $checks = [
            'mongodb' => $this->check('mongodb', fn () => $this->mongo()->getDatabase()->command(['ping' => 1])),
            'redis' => $this->check('redis', fn () => Redis::connection()->ping()),
            'queue' => $this->check('queue', function () {
                $oldest = DB::connection('mongodb')->table(config('queue.connections.mongodb.collection', 'jobs'))
                    ->whereNull('reserved_at')
                    ->min('available_at');

                if ($oldest !== null && $oldest < now()->getTimestamp() - self::QUEUE_STALLED_AFTER_SECONDS) {
                    throw new \RuntimeException('The oldest waiting job is older than '.self::QUEUE_STALLED_AFTER_SECONDS.' seconds.');
                }
            }),
        ];
        $healthy = ! in_array('fail', $checks, true);

        return response()->json(['status' => $healthy ? 'ok' : 'fail', 'checks' => $checks], $healthy ? 200 : 503, [
            'Cache-Control' => 'no-store',
        ]);
    }

    private function mongo(): Connection
    {
        /** @var Connection */
        return DB::connection('mongodb');
    }

    private function check(string $name, callable $probe): string
    {
        try {
            $probe();

            return 'ok';
        } catch (Throwable $exception) {
            Log::warning("Health check {$name} failed: {$exception->getMessage()}");

            return 'fail';
        }
    }
}
