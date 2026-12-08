<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('contact_id');
            $table->unsignedBigInteger('instance_id');
            $table->unsignedBigInteger('user_id')->nullable(); // null: received or sent from the phone
            $table->string('direction', 3);                     // in | out
            $table->string('type', 20);
            $table->text('body')->nullable();
            $table->jsonb('metadata')->nullable();              // location, vcard, reaction target, original type...
            $table->boolean('automated')->default(false);       // greeting/away/closing messages

            $table->string('media_status', 20)->nullable();     // pending | ready | failed
            $table->string('media_path')->nullable();
            $table->string('media_mime')->nullable();
            $table->string('media_name')->nullable();
            $table->unsignedBigInteger('media_size')->nullable();

            $table->string('wa_message_id')->nullable();
            $table->unsignedBigInteger('quoted_message_id')->nullable();
            $table->string('quoted_wa_message_id')->nullable();

            $table->string('status', 20)->default('pending');
            $table->text('error')->nullable();
            $table->jsonb('raw_payload')->nullable();

            $table->timestamp('sent_at')->nullable();           // WhatsApp timestamp (or our send time)
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['instance_id', 'wa_message_id']);
            $table->index(['tenant_id', 'conversation_id', 'id']);
            $table->index(['tenant_id', 'contact_id', 'id']);

            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'contact_id'])->references(['tenant_id', 'id'])->on('contacts')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'instance_id'])->references(['tenant_id', 'id'])->on('instances');
        });

        DB::statement('ALTER TABLE messages ADD CONSTRAINT messages_tenant_user_fk FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id) ON DELETE SET NULL (user_id)');
        DB::statement('ALTER TABLE messages ADD CONSTRAINT messages_tenant_quoted_fk FOREIGN KEY (tenant_id, quoted_message_id) REFERENCES messages (tenant_id, id) ON DELETE SET NULL (quoted_message_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
    }
};
