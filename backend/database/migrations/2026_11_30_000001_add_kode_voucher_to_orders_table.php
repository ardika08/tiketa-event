<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('kode_voucher')->nullable()->after('voucher_id');
        });

        // Best-effort backfill: existing orders retain the current voucher code
        // where the voucher record still exists. Past edits/deletions cannot be
        // reconstructed because the old schema stored only voucher_id.
        DB::table('vouchers')
            ->select(['id', 'kode'])
            ->orderBy('id')
            ->chunkById(500, function ($vouchers): void {
                foreach ($vouchers as $voucher) {
                    DB::table('orders')
                        ->where('voucher_id', $voucher->id)
                        ->whereNull('kode_voucher')
                        ->update(['kode_voucher' => $voucher->kode]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('kode_voucher');
        });
    }
};
