<?php

/**
 * Core application configuration.
 */
return [
    'name' => env('APP_NAME', 'Vayu'),

    'env' => env('APP_ENV', 'production'),

    'debug' => filter_var(env('APP_DEBUG', false), FILTER_VALIDATE_BOOLEAN),

    'url' => env('APP_URL', null),

    'key' => env('APP_KEY', null),

    'timezone' => env('APP_TIMEZONE', 'UTC'),

    // Logging channel: 'daily' or 'single'
    'log' => env('LOG_CHANNEL', 'daily'),

    // Application console commands, added to `php vayu` alongside the framework's.
    'commands' => [
        App\Console\Commands\InventoryCheckCommand::class,
        App\Console\Commands\PaymentExpireCommand::class,
        App\Console\Commands\AdminInstallCommand::class,
        App\Console\Commands\AdminRolesCommand::class,
        App\Console\Commands\StoreDemoAccountCommand::class,
        App\Console\Commands\AppReleaseCommand::class,
    ],
];
