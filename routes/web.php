<?php

use App\Http\Controllers\App\MediaController;
use App\Http\Controllers\Webhooks\EvolutionWebhookController;
use App\Http\Middleware\EnsureTenantIsActive;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/app');

// Outside CSRF (see bootstrap/app.php); the random token identifies instance and tenant.
Route::post('/webhooks/evolution/{token}', EvolutionWebhookController::class)
    ->where('token', '[A-Za-z0-9]{32,128}')
    ->middleware('throttle:evolution-webhooks')
    ->name('webhooks.evolution');

// Media of a message, authorized by the conversation policy (tenant users only).
Route::middleware(['auth:web', EnsureTenantIsActive::class])
    ->get('/app/media/{message}', MediaController::class)
    ->whereNumber('message')
    ->name('media.show');
