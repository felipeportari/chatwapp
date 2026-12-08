<?php

use App\Http\Controllers\Webhooks\EvolutionWebhookController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/app');

// Outside CSRF (see bootstrap/app.php); the random token identifies instance and tenant.
Route::post('/webhooks/evolution/{token}', EvolutionWebhookController::class)
    ->where('token', '[A-Za-z0-9]{32,128}')
    ->middleware('throttle:evolution-webhooks')
    ->name('webhooks.evolution');
