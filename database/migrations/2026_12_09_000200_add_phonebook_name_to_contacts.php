<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            // Name saved for this number in the address book of the company's connected phone
            // (learned from Evolution's contact events). Never sent to the customer.
            $table->string('phonebook_name')->nullable()->after('push_name');
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('phonebook_name');
        });
    }
};
