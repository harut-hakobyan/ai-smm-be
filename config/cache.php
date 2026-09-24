<?php
use Illuminate\Support\Str;
return [
    'default' => env('CACHE_STORE', 'redis'),
    'stores' => [
        'database' => ['driver' => 'database', 'table' => 'cache'],
        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_CACHE_CONNECTION', 'cache'),
            'lock_connection' => env('REDIS_CACHE_LOCK_CONNECTION', 'default'),
        ],
        'array' => ['driver' => 'array', 'serialize' => false],
    ],
    'prefix' => env('CACHE_PREFIX', Str::slug((string) env('APP_NAME', 'ai-smm')).'-cache-'),
];
