<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Evolution echoes the webhook URL (with the webhook token) in `destination`.
 * Events stored before the controller dropped it keep a copy of the secret.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("update webhook_events set payload = payload - 'destination' where jsonb_exists(payload, 'destination')");
    }

    public function down(): void
    {
        // The removed tokens are not restored.
    }
};
