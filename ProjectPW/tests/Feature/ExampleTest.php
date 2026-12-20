<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
    }

    public function test_public_pages_expose_canonical_and_social_metadata(): void
    {
        config(['app.url' => 'https://hotel.example.com']);

        $this->get('/')->assertOk()
            ->assertSee('<link rel="canonical" href="https://hotel.example.com/">', false)
            ->assertSee('property="og:title"', false)
            ->assertSee('property="og:url" content="https://hotel.example.com/"', false)
            ->assertSee('name="twitter:card"', false)
            ->assertSee('<h1 class="hero_title', false)
            ->assertSee('<span>Grand Hotel Misurina</span>', false)
            ->assertDontSee('<h4>Grand Hotel Misurina</h4>', false)
            ->assertSee('rel="preload" as="image"', false);

        $this->get('/book')->assertOk()
            ->assertSee('<link rel="canonical" href="https://hotel.example.com/book">', false)
            ->assertSee('property="og:description"', false)
            ->assertSee('property="og:url" content="https://hotel.example.com/book"', false);
    }

    public function test_account_and_admin_pages_are_not_indexed(): void
    {
        foreach (['/admin', '/profile', '/login', '/register', '/forgot-password'] as $path) {
            $this->get($path)->assertOk()
                ->assertSee('<meta name="robots" content="noindex, nofollow">', false);
        }
    }

    public function test_crawler_files_list_only_public_pages_and_use_the_configured_app_url(): void
    {
        config(['app.url' => 'https://hotel.example.com/']);

        $this->get('/robots.txt')->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSee('Sitemap: https://hotel.example.com/sitemap.xml');

        $this->get('/sitemap.xml')->assertOk()
            ->assertHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->assertSee('<loc>https://hotel.example.com/</loc>', false)
            ->assertSee('<loc>https://hotel.example.com/book</loc>', false)
            ->assertDontSee('/admin', false)
            ->assertDontSee('/profile', false);
    }

    public function test_public_page_photos_use_optimized_formats_and_descriptive_alt_text(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('assets/906353463.webp', false)
            ->assertSee('assets/destination-lago-braies.webp', false)
            ->assertSee('alt="Indoor swimming pool with blue water and tile-lined sides"', false)
            ->assertSee('loading="lazy" decoding="async"', false);

        foreach ([
            '906353463',
            '818387940',
            '818389471',
            '820795496',
            '818389521',
            'destination-lago-braies',
            'destination-alpe-siusi',
            'destination-tre-cime',
        ] as $image) {
            $this->assertFileExists(public_path("assets/{$image}.webp"));
        }
    }
}
