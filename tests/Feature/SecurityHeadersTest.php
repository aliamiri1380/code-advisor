<?php

namespace Tests\Feature;

use Tests\TestCase;

final class SecurityHeadersTest extends TestCase
{
    public function test_security_headers_and_csp_are_applied_to_responses(): void
    {
        $this->withoutVite();
        config(['app.url' => 'https://reviews.example.test', 'inertia.ssr.enabled' => false]);

        $response = $this->get('/')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');

        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
        $this->assertStringContainsString("base-uri 'self'", $csp);
        $this->assertFalse($response->headers->has('X-Powered-By'));
    }

    public function test_hsts_is_not_sent_for_plain_http_deployments(): void
    {
        $this->withoutVite();
        config(['app.url' => 'http://localhost:8000', 'inertia.ssr.enabled' => false]);

        $this->get('/')
            ->assertOk()
            ->assertHeaderMissing('Strict-Transport-Security')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }
}
