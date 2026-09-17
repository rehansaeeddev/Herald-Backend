<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * The root redirects into the embedded SPA (see EmbeddedShellTest for the
     * full behaviour, including query-string passthrough).
     */
    public function test_the_root_redirects_into_the_app(): void
    {
        $this->get('/')->assertRedirect('/app');
    }
}
