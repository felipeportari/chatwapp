<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each automatic message goes at most once per conversation; the column is
        // claimed with a conditional UPDATE before sending.
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('greeting_sent_at')->nullable();
            $table->timestamp('away_sent_at')->nullable();
            $table->timestamp('closing_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['greeting_sent_at', 'away_sent_at', 'closing_sent_at']);
        });
    }
};
