<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tiket addon: tiket tambahan yang hanya boleh dibeli orang yang SUDAH punya
 * tiket lunas di event yang sama (mis. istri sudah beli tiket Rp500rb, lalu
 * mau mengajak suami dengan tiket addon Rp150rb).
 *
 * Kenapa penanda di ticket_types, bukan tabel baru:
 *  - Addon tetap jenis tiket biasa, jadi kuota, harga, sesi check-in, form
 *    formulir, dan laporan yang sudah ada langsung ikut tanpa diubah.
 *  - Yang berbeda hanya SIAPA yang boleh membelinya. Itu dijaga di alur
 *    checkout addon (wajib kode pesanan induk yang lunas), bukan di struktur
 *    data tiketnya.
 *
 * `addon_dari_order_id` di orders menautkan pesanan addon ke pesanan induk.
 * Null = pesanan biasa. Ini yang membuat laporan bisa membedakan "pembeli
 * baru" dari "addon dari pembeli lama" tanpa menebak dari nama/email.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_types', function (Blueprint $table) {
            // Addon tidak pernah tampil di daftar tiket publik; hanya terbuka
            // lewat alur "Beli Addon" yang memvalidasi kode pesanan induk.
            $table->boolean('is_addon')->default(false)->after('sembunyi');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('addon_dari_order_id')->nullable()->after('event_id')
                ->constrained('orders')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('addon_dari_order_id');
        });

        Schema::table('ticket_types', function (Blueprint $table) {
            $table->dropColumn('is_addon');
        });
    }
};
