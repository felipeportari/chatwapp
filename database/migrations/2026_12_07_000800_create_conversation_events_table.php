<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Internal notes and system events. Kept apart from messages so nothing
        // internal can ever be sent to the customer.
        Schema::create('conversation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('type', 20);
            $table->text('body')->nullable();
            $table->jsonb('data')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'conversation_id', 'created_at']);
            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE conversation_events ADD CONSTRAINT conversation_events_tenant_user_fk FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id) ON DELETE SET NULL (user_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_events');
    }
};
