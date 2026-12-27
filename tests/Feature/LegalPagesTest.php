<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Privacy Policy and Terms pages (2026-12-27). */
class LegalPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_privacy_and_terms_pages_load_for_guests(): void
    {
        $this->get('/privacy')->assertOk()->assertSee('Privacy Policy')->assertSee('MAC address');
        $this->get('/terms')->assertOk()->assertSee('Terms of Service')->assertSee('Acceptable use');
    }

    public function test_footer_links_to_both_pages(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('href="'.route('privacy').'"', false)
            ->assertSee('href="'.route('terms').'"', false);
    }
}
