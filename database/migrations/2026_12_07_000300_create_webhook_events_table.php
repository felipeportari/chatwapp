<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('instance_id');
            $table->string('event', 60);
            $table->jsonb('payload');
            $table->timestamp('processed_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index('created_at');
            $table->index(['tenant_id', 'instance_id', 'event']);
            $table->foreign(['tenant_id', 'instance_id'])->references(['tenant_id', 'id'])->on('instances')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
