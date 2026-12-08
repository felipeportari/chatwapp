<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Protocol numbers are sequential per tenant and year.
        Schema::create('protocol_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('last_value')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'year']);
        });

        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('contact_id');
            $table->unsignedBigInteger('instance_id');
            $table->unsignedBigInteger('department_id');
            $table->unsignedBigInteger('user_id')->nullable(); // assigned agent
            $table->string('status', 20)->default('pending');
            $table->string('protocol', 20);
            $table->unsignedInteger('unread_count')->default(0);
            $table->text('last_message_preview')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('first_response_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'protocol']);
            $table->index(['tenant_id', 'status', 'last_message_at']);
            $table->index(['tenant_id', 'department_id', 'status']);
            $table->index(['tenant_id', 'user_id', 'status']);
            $table->index(['tenant_id', 'contact_id']);

            $table->foreign(['tenant_id', 'contact_id'])->references(['tenant_id', 'id'])->on('contacts')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'instance_id'])->references(['tenant_id', 'id'])->on('instances');
            $table->foreign(['tenant_id', 'department_id'])->references(['tenant_id', 'id'])->on('departments');
        });

        // Deleting a user unassigns the conversation but must never touch tenant_id (PG15+ column list).
        DB::statement('ALTER TABLE conversations ADD CONSTRAINT conversations_tenant_user_fk FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id) ON DELETE SET NULL (user_id)');

        // At most one unfinished conversation per contact and instance.
        DB::statement("CREATE UNIQUE INDEX conversations_one_active_unique ON conversations (tenant_id, contact_id, instance_id) WHERE status <> 'closed'");
    }

    public function down(): void
    {
        Schema::dropIfExists('conversations');
        Schema::dropIfExists('protocol_sequences');
    }
};
