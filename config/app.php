<?php

// In the Docker image the entrypoint generates one persistent key in the shared
// storage volume and exports it as APP_KEY. Fall back to the same file so
// `docker compose exec` Artisan commands see the deployment key too.
$key = env('APP_KEY');
if (! is_string($key) || $key === '') {
    $path = env('CODEADVISOR_APP_KEY_FILE', dirname(__DIR__).'/storage/app/app-key');
    $key = is_string($path) && is_readable($path) ? trim((string) file_get_contents($path)) : null;
}

return [
    'key' => is_string($key) && $key !== '' ? $key : null,
];
