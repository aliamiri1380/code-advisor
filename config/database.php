<?php

return [
    'connections' => [
        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('POSTGRES_HOST', env('DB_HOST', '127.0.0.1')),
            'port' => env('POSTGRES_PORT', env('DB_PORT', '5432')),
            'database' => env('POSTGRES_DB', env('DB_DATABASE', 'laravel')),
            'username' => env('POSTGRES_USER', env('DB_USERNAME', 'root')),
            'password' => env('POSTGRES_PASSWORD', env('DB_PASSWORD', '')),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'mask_bindings_in_exception_messages' => env('DB_MASK_BINDINGS', false),
            'search_path' => 'public',
            'sslmode' => 'prefer',
            'pooled' => env('DB_POOLED', false),
            'direct' => array_filter([
                'host' => env('DB_DIRECT_HOST'),
                'port' => env('DB_DIRECT_PORT'),
                'username' => env('DB_DIRECT_USERNAME'),
                'password' => env('DB_DIRECT_PASSWORD'),
                'sslmode' => env('DB_DIRECT_SSLMODE'),
            ]),
        ],
    ],
];
