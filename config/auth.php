<?php

use App\Models\PlatformAdmin;
use App\Models\User;

return [

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    'guards' => [
        // Tenant users (panel /app).
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],

        // Platform administrators (panel /admin), separate table.
        'platform' => [
            'driver' => 'session',
            'provider' => 'platform_admins',
        ],
    ],

    'providers' => [
        'users' => [
            'driver' => 'cross_tenant_eloquent',
            'model' => User::class,
        ],

        'platform_admins' => [
            'driver' => 'eloquent',
            'model' => PlatformAdmin::class,
        ],
    ],

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => 'password_reset_tokens',
            'expire' => 60 * 24 * 3, // invitation links stay valid for 3 days
            'throttle' => 60,
        ],

        'platform_admins' => [
            'provider' => 'platform_admins',
            'table' => 'platform_password_reset_tokens',
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

];
