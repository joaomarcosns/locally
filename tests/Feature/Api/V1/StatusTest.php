<?php

namespace Tests\Feature\Api\V1;

use Tests\TestCase;

class StatusTest extends TestCase
{
    public function test_status_returns_api_version_without_a_token()
    {
        $this->getJson('/api/v1/status')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'name' => config('app.name'),
                    'api_version' => 'v1',
                ],
            ]);
    }

    public function test_api_docs_are_served_locally()
    {
        $this->app['env'] = 'local';

        $this->get('/docs/api')->assertOk();
        $this->getJson('/docs/api.json')
            ->assertOk()
            ->assertJsonPath('info.title', 'Locally API')
            ->assertJsonPath('servers.0.url', url('api/v1'))
            ->assertJsonStructure(['paths' => ['/status' => ['get']]]);
    }

    public function test_api_docs_are_hidden_outside_local()
    {
        $this->get('/docs/api')->assertForbidden();
    }
}
