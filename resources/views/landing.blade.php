<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <meta name="description" content="{{ $description }}">
    <link rel="canonical" href="{{ $canonical }}">
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="CodeAdvisor">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:url" content="{{ $canonical }}">
    <meta property="og:image" content="{{ $socialImage }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="CodeAdvisor. See the change. Know the impact.">
    <meta name="twitter:card" content="summary_large_image">
    <script type="application/ld+json">{!! Illuminate\Support\Js::encode([
        '@context' => 'https://schema.org',
        '@type' => 'WebApplication',
        'name' => 'CodeAdvisor',
        'url' => $canonical,
        'description' => $description,
        'applicationCategory' => 'DeveloperApplication',
        'operatingSystem' => 'Web',
    ]) !!}</script>
    <script>
        if (location.hash === '#/' || location.hash.startsWith('#/organizations/')) {
            location.replace({{ Illuminate\Support\Js::from($page['props']['workspaceUrl']) }} + location.search + location.hash);
        }
    </script>
    @include('partials.theme')
    @vite('resources/js/landing.jsx')
    @inertiaHead
</head>
<body>
    @inertia
</body>
</html>
