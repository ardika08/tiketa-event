<?php

// Koreksi sisa_kuota SATU jenis tiket berdasarkan data order yang ada,
// dengan pratinjau dulu (dry-run default).
//
// Pakai:
//   php koreksi-sisa-kuota.php 14            -> PRATINJAU (tidak mengubah)
//   php koreksi-sisa-kuota.php 14 --execute  -> terapkan koreksi
//
// Rumus sama dengan nontix:reconcile-stock (backend/app/Console/Commands/
// ReconcileStock.php): sisa = kuota - terjual_lunas - pending_belum_lewat_batas.
// Aman untuk dijalankan kapan pun setelah order duplikat dihapus.

$autoload = null;
foreach ([__DIR__ . '/vendor/autoload.php', __DIR__ . '/../../backend/vendor/autoload.php'] as $candidate) {
    if (file_exists($candidate)) {
        $autoload = $candidate;
        break;
    }
}
if (! $autoload) {
    fwrite(STDERR, "vendor/autoload.php tidak ditemukan. Salin skrip ini ke folder backend (samping vendor/) lalu jalankan lagi.\n");
    exit(3);
}
require $autoload;

$app = require_once __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Enums\OrderStatus;
use App\Support\StockLedger;
use Illuminate\Support\Facades\DB;

$ticketTypeId = (int) ($argv[1] ?? 0);
$execute = in_array('--execute', $argv, true);

if ($ticketTypeId <= 0) {
    fwrite(STDERR, "Kode jenis tiket wajib: php koreksi-sisa-kuota.php <ticket_type_id> [--execute]\n");
    exit(1);
}

$tt = DB::table('ticket_types')->where('id', $ticketTypeId)->first();
if (! $tt) {
    fwrite(STDERR, "Jenis tiket {$ticketTypeId} tidak ditemukan.\n");
    exit(1);
}

echo $execute ? "MODE: EKSEKUSI\n\n" : "MODE: PRATINJAU (tambah --execute untuk terapkan)\n\n";

$terpakaiLunas = (int) DB::table('order_items')
    ->join('orders', 'orders.id', '=', 'order_items.order_id')
    ->where('order_items.ticket_type_id', $ticketTypeId)
    ->where('orders.status', OrderStatus::PAID->value)
    ->sum('order_items.jumlah');

$grace = max(0, (int) config('nontix.expiry_grace_minutes'));
$terpakaiPending = (int) DB::table('order_items')
    ->join('orders', 'orders.id', '=', 'order_items.order_id')
    ->where('order_items.ticket_type_id', $ticketTypeId)
    ->where('orders.status', OrderStatus::PENDING->value)
    ->where('orders.batas_bayar', '>', now()->subMinutes($grace))
    ->sum('order_items.jumlah');

$seharusnya = max(0, (int) $tt->kuota - $terpakaiLunas - $terpakaiPending);
$sisaLama = (int) $tt->sisa_kuota;

echo "Jenis tiket : {$tt->nama_tiket} (id {$tt->id})\n";
echo "kuota        : {$tt->kuota}\n";
echo "terjual lunas: {$terpakaiLunas}\n";
echo "pending aktif: {$terpakaiPending}\n";
echo "sisa sekarang: {$sisaLama}\n";
echo "sisa seharusnya: {$seharusnya} (selisih " . ($seharusnya - $sisaLama > 0 ? '+' : '') . ($seharusnya - $sisaLama) . ")\n";

if ($seharusnya === $sisaLama) {
    echo "Sudah konsisten, tidak ada yang perlu dikoreksi.\n";
    exit(0);
}

if (! $execute) {
    echo "\n(PRATINJAU) Belum ada yang diubah. Jalankan ulang dengan --execute.\n";
    exit(0);
}

DB::table('ticket_types')->where('id', $ticketTypeId)->update(['sisa_kuota' => $seharusnya]);

// Ledger manual dengan model yang sudah membaca nilai baru (aturan StockLedger:
// setiap perubahan wajib berjejak).
$model = \App\Models\TicketType::query()->find($ticketTypeId);
StockLedger::record(
    $model,
    $seharusnya - $sisaLama,
    StockLedger::RECONCILE,
    "koreksi sisa-kuota manual, sekarang={$sisaLama}, seharusnya={$seharusnya}",
);

echo "\nDikoreksi: sisa_kuota {$sisaLama} -> {$seharusnya}\n";
echo "Cek ulang: " . DB::table('ticket_types')->where('id', $ticketTypeId)->value('sisa_kuota') . "\n";
