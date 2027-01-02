<?php

namespace Tests\Feature\Api\V1;

use App\Support\TranslationFile;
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

    public function test_reference_describes_branch_inputs_project_errors_and_export_formats(): void
    {
        $this->app['env'] = 'local';
        $paths = $this->getJson('/docs/api.json')->assertOk()->json('paths');
        $branches = $paths['/projects/{project}/branches'];
        $merge = $paths['/projects/{project}/branches/merge'];

        foreach ([$branches['delete'], $merge['get']] as $operation) {
            $branch = collect($operation['parameters'])->firstWhere('name', 'branch');
            $this->assertSame('query', $branch['in']);
            $this->assertTrue($branch['required']);
        }
        $this->assertTrue($merge['post']['requestBody']['required']);
        $this->assertArrayHasKey('application/problem+json', $merge['post']['responses'][409]['content']);
        $this->assertContains('branch', $merge['post']['requestBody']['content']['application/json']['schema']['required']);

        foreach ($paths as $path => $operations) {
            foreach ($operations as $operation) {
                if (str_starts_with($path, '/projects/')) {
                    foreach ([401, 403] as $status) {
                        $this->assertArrayHasKey('application/problem+json', $operation['responses'][$status]['content']);
                    }
                } else {
                    $this->assertSame([], $operation['security']);
                }
            }
        }

        $export = $paths['/projects/{project}/locales/{locale}/translations']['get'];
        $this->assertEqualsCanonicalizing(
            array_keys(TranslationFile::FORMATS),
            collect($export['responses'][200]['content'])->flatMap(fn ($media) => array_keys($media['examples']))->all()
        );
        $this->assertEqualsCanonicalizing([
            'application/json', 'application/xml', 'text/plain', 'application/xliff+xml', 'text/x-gettext-translation',
        ], array_keys($export['responses'][200]['content']));
    }

    public function test_api_docs_are_hidden_outside_local()
    {
        $this->get('/docs/api')->assertForbidden();
    }
}
