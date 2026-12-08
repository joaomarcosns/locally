<?php

namespace Tests\Feature;

use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshMongoDatabase;

    public function test_returns_a_successful_response()
    {
        $response = $this->get(route('home'));

        $response->assertOk();
    }
}
