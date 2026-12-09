<?php

namespace Tests\Feature;

use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_health_returns_status_up(): void
    {
        $this->getJson('/health')
            ->assertOk()
            ->assertExactJson(['status' => 'UP']);
    }

    public function test_every_response_says_which_instance_served_it(): void
    {
        $this->getJson('/health')->assertHeader('X-Instance', gethostname());
        // Errors too: the header comes from a global middleware.
        $this->getJson('/nope')->assertNotFound()->assertHeader('X-Instance', gethostname());
    }

    public function test_legacy_up_route_is_not_exposed(): void
    {
        $this->getJson('/up')->assertNotFound();
    }
}
