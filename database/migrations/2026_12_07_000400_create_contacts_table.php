<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name')->nullable();       // set by agents
            $table->string('push_name')->nullable();  // name the contact uses on WhatsApp
            $table->string('phone', 32)->nullable();  // digits only, derived from jid
            $table->string('jid')->nullable();        // 5511...@s.whatsapp.net (identity)
            $table->string('lid')->nullable();        // ...@lid (privacy id)
            $table->text('avatar_url')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'phone']);
        });

        // Identity is the JID returned by WhatsApp: one contact per jid/lid inside a tenant.
        DB::statement('CREATE UNIQUE INDEX contacts_tenant_jid_unique ON contacts (tenant_id, jid) WHERE jid IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX contacts_tenant_lid_unique ON contacts (tenant_id, lid) WHERE lid IS NOT NULL');
        DB::statement('ALTER TABLE contacts ADD CONSTRAINT contacts_identity_check CHECK (jid IS NOT NULL OR lid IS NOT NULL)');
    }

    public function down(): void
    {
        Schema::dropIfExists('contacts');
    }
};
