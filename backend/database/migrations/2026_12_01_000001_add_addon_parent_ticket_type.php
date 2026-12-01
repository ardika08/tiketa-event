<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_types', function (Blueprint $table) {
            $table->foreignId('addon_for_ticket_type_id')
                ->nullable()
                ->after('is_addon')
                ->constrained('ticket_types')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ticket_types', function (Blueprint $table) {
            $table->dropConstrainedForeignId('addon_for_ticket_type_id');
        });
    }
};
