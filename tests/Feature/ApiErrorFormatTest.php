<?php

namespace Tests\Feature;

use Tests\TestCase;

class ApiErrorFormatTest extends TestCase
{
    public function test_an_unauthenticated_request_returns_the_unauthenticated_code(): void
    {
        $this->getJson(route('v1.store.me.show'))
            ->assertUnauthorized()
            ->assertJsonPath('code', 'unauthenticated')
            ->assertJsonStructure(['code', 'message']);
    }

    public function test_an_unauthenticated_request_without_a_json_accept_header_still_gets_json(): void
    {
        $this->get(route('v1.store.me.show'))
            ->assertUnauthorized()
            ->assertJsonPath('code', 'unauthenticated');
    }

    public function test_an_unknown_api_route_returns_the_not_found_code(): void
    {
        $this->getJson('/api/v1/does-not-exist')
            ->assertNotFound()
            ->assertJsonPath('code', 'not_found');
    }
}
