<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * The home page always redirects: to the review screen when logged in, to the login form otherwise.
     */
    public function test_the_home_page_redirects(): void
    {
        $response = $this->get('/');

        $response->assertRedirect();
    }
}
