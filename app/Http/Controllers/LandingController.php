<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Inertia\Inertia;

final class LandingController
{
    public function show(): \Inertia\Response
    {
        $canonical = $this->homeUrl();

        return Inertia::render('Landing', [
            'workspaceUrl' => route('workspace', absolute: false),
            'signupUrl' => route('workspace', ['signup' => 1], absolute: false),
        ])->rootView('landing')->withViewData([
            'canonical' => $canonical,
            'title' => 'CodeAdvisor | AI Code Review for GitLab and the CLI',
            'description' => 'Review GitLab merge requests, branches, and local changes with repository-aware AI code review, source-verified findings, and independent security scans.',
            'socialImage' => $canonical.'images/codeadvisor-social.png',
        ]);
    }

    public function robots(): Response
    {
        return response("User-agent: *\nDisallow: /api/\nSitemap: {$this->homeUrl()}sitemap.xml\n", 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }

    public function sitemap(): Response
    {
        $location = htmlspecialchars($this->homeUrl(), ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return response(<<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
                <url><loc>{$location}</loc></url>
            </urlset>
            XML, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    private function homeUrl(): string
    {
        return rtrim(config('app.url'), '/').'/';
    }
}
