<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class HealthTest extends TestCase
{
    use RefreshMongoDatabase;

    public function test_it_reports_each_dependency_without_error_details()
    {
        Redis::shouldReceive('connection->ping')->once()->andReturn(true);

        $this->get('/health')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['status' => 'ok', 'checks' => ['mongodb' => 'ok', 'redis' => 'ok', 'queue' => 'ok']]);

        // A job nobody took for ten minutes: the worker is down.
        DB::connection('mongodb')->table('jobs')->insert([
            'queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->subMinutes(10)->getTimestamp(), 'created_at' => now()->subMinutes(10)->getTimestamp(),
        ]);
        Redis::shouldReceive('connection->ping')->andThrow(new \RuntimeException('secret host 10.0.0.5 refused'));

        $response = $this->get('/health')
            ->assertStatus(503)
            ->assertExactJson(['status' => 'fail', 'checks' => ['mongodb' => 'ok', 'redis' => 'fail', 'queue' => 'fail']]);
        $this->assertStringNotContainsString('10.0.0.5', $response->getContent());
        $this->assertNull($response->headers->getCookies()[0] ?? null);
    }
}
