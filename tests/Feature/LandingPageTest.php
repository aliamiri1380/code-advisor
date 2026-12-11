<?php

namespace Tests\Feature;

use Tests\TestCase;

final class LandingPageTest extends TestCase
{
    public function test_landing_metadata_uses_the_public_origin_behind_a_proxy(): void
    {
        $this->withoutVite();
        config(['app.url' => 'https://reviews.example.test', 'inertia.ssr.enabled' => false]);

        $landing = $this->get('/?utm_source=example')
            ->assertOk()
            ->assertHeader('Vary', 'X-Inertia')
            ->assertSee('<link rel="canonical" href="https://reviews.example.test/">', false)
            ->assertSee('https://reviews.example.test/images/codeadvisor-social.png')
            ->assertInertia(fn ($page) => $page->component('Landing')
                ->where('workspaceUrl', '/workspace')
                ->where('signupUrl', '/workspace?signup=1'));

        $this->assertSame(1, preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $landing->getContent(), $matches));
        $metadata = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('WebApplication', $metadata['@type']);
        $this->assertSame('https://reviews.example.test/', $metadata['url']);

        $this->get('/sitemap.xml')->assertOk()->assertSee('<loc>https://reviews.example.test/</loc>', false);
        $this->get('/robots.txt')->assertOk()->assertSee('Sitemap: https://reviews.example.test/sitemap.xml');
    }

    public function test_workspace_shell_is_still_available_to_guests_and_excluded_from_indexing(): void
    {
        $this->withoutVite();

        $this->get('/workspace')
            ->assertOk()
            ->assertSee('name="robots" content="noindex"', false)
            ->assertSee('name="csrf-token"', false)
            ->assertSee('id="codeadvisor"', false);
    }
}
