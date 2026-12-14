<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * The application intentionally has no public homepage route.
     */
    public function test_the_application_does_not_expose_an_unconfigured_homepage(): void
    {
        $response = $this->get('/');

        $response->assertNotFound();
    }
}
