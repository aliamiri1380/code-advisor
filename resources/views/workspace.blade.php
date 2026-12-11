<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>CodeAdvisor · Review workspace</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    @include('partials.theme')
    @vite('resources/js/app.jsx')
</head>
<body>
    <div id="codeadvisor"></div>
    <noscript>Enable JavaScript to open the CodeAdvisor workspace.</noscript>
</body>
</html>
