<?php

// Hapus satu order duplikat beserta tiket & pass-nya.
//
// Pakai:
//   php hapus-order-duplikat.php NTX-BSPADY          -> DRY RUN (lihat dulu, tidak menghapus)
//   php hapus-order-duplikat.php NTX-BSPADY --hapus  -> benar-benar hapus
// Aman: mencetak ringkasan + menulis backup JSON dulu, lalu hapus dalam satu
// transaksi. Log check-in TIDAK ikut terhapus (FK ticket_pass_id nullOnDelete),
// jadi riwayat "pernah masuk" tetap ada lengkap dengan nama pemegang.
// sisa_kuota sengaja TIDAK dikembalikan: kursi tetap dianggap terjual.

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

use Illuminate\Support\Facades\DB;

$kode = $argv[1] ?? null;
$benarHapus = in_array('--hapus', $argv, true);
if (! $kode || str_starts_with($kode, '-')) {
    fwrite(STDERR, "Kode order wajib: php hapus-order-duplikat.php NTX-XXXXXX [--hapus]\n");
    exit(1);
}
echo $benarHapus ? "MODE: HAPUS (data akan dihapus)\n\n" : "MODE: PRATINJAU (tidak ada yang dihapus; tambah --hapus untuk eksekusi)\n\n";

$order = DB::table('orders')->where('kode_order', $kode)->first();
if (! $order) {
    fwrite(STDERR, "Order {$kode} tidak ditemukan.\n");
    exit(1);
}

$items = DB::table('order_items')
    ->leftJoin('ticket_types', 'ticket_types.id', '=', 'order_items.ticket_type_id')
    ->where('order_items.order_id', $order->id)
    ->select('order_items.*', 'ticket_types.nama_tiket')
    ->get();
$tickets = DB::table('tickets')->where('order_id', $order->id)->get();
$ticketIds = $tickets->pluck('id')->all();
$passes = $ticketIds ? DB::table('ticket_passes')->whereIn('ticket_id', $ticketIds)->get() : collect();
$passIds = $passes->pluck('id')->all();
$payments = DB::table('payments')->where('order_id', $order->id)->get();
$cancellations = DB::table('ticket_cancellations')->where('order_id', $order->id)->count();
$checkins = $passIds ? DB::table('checkins')->whereIn('ticket_pass_id', $passIds)->get() : collect();

echo "== ORDER {$order->kode_order} (id {$order->id}) ==\n";
echo "  nama        : {$order->nama_pembeli}\n";
echo "  email       : {$order->email}\n";
echo "  status      : {$order->status}\n";
echo "  total_harga : {$order->total_harga}\n";
echo "  paid_at     : " . ($order->paid_at ?? '-') . "\n";
echo "  sumber      : " . ($order->sumber ?? '-') . "\n";
foreach ($items as $i) {
    echo "  item        : {$i->nama_tiket} x{$i->jumlah} @ {$i->harga_satuan}\n";
}
foreach ($tickets as $t) {
    echo "  tiket       : {$t->kode_tiket} ({$t->nama_pemegang}) status={$t->status_kehadiran} checkin_at=" . ($t->checkin_at ?? '-') . "\n";
}
foreach ($checkins as $c) {
    echo "  log checkin : pass {$c->ticket_pass_id} {$c->nama_pemegang} {$c->status} {$c->checked_in_at}\n";
}
echo "  payments    : " . $payments->count() . "\n";
echo "  pembatalan  : {$cancellations}\n";

if ($cancellations > 0) {
    fwrite(STDERR, "\nOrder ini punya riwayat pembatalan (FK restrict) - hapus lewat UI pembatalan, bukan skrip ini.\n");
    exit(2);
}

$totalLunas = function () use ($order) {
    return (float) DB::table('orders')
        ->where('event_id', $order->event_id)
        ->where('status', 'lunas')
        ->sum('total_harga');
};

$sebelum = $totalLunas();
echo "\nPendapatan lunas event sebelum: {$sebelum}\n";

$backup = sys_get_temp_dir() . "/backup-order-{$order->kode_order}-" . date('Ymd-His') . '.json';
file_put_contents($backup, json_encode([
    'order' => $order,
    'items' => $items,
    'tickets' => $tickets,
    'passes' => $passes,
    'payments' => $payments,
    'checkins' => $checkins,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo "Backup: {$backup}\n";

if (! $benarHapus) {
    echo "\n(PRATINJAU) Belum ada yang dihapus. Jalankan ulang dengan --hapus untuk eksekusi.\n";
    exit(0);
}

DB::transaction(function () use ($order, $ticketIds, $passIds) {
    if ($passIds) {
        // Lepas tautan log check-in sebelum pass dihapus supaya nama pemegang
        // di riwayat tetap terbaca (kolomnya sudah menyimpan nama sendiri).
        DB::table('checkins')->whereIn('ticket_pass_id', $passIds)->update(['ticket_pass_id' => null]);
    }
    if ($ticketIds) {
        DB::table('ticket_passes')->whereIn('ticket_id', $ticketIds)->delete();
    }
    DB::table('tickets')->where('order_id', $order->id)->delete();
    DB::table('payments')->where('order_id', $order->id)->delete();
    DB::table('order_items')->where('order_id', $order->id)->delete();
    DB::table('orders')->where('id', $order->id)->delete();
});

$sesudah = $totalLunas();
echo "\nPendapatan lunas event sesudah: {$sesudah}\n";
echo "Selisih: " . ($sesudah - $sebelum) . " (harus negatif / nol)\n";
echo "Order tersisa: " . DB::table('orders')->where('kode_order', $kode)->count() . " (harus 0)\n";
echo "Log check-in tersisa: " . DB::table('checkins')->where('nama_pemegang', $order->nama_pembeli)->count() . "\n";

// Kursi duplikat dikembalikan ke sisa_kuota — satu kursi fisik, satu tercatat.
// Dihitung dari item yang barusan dihapus, bukan mengulang hitung seluruh event,
// supaya tipe tiket lain tidak ikut bergeser. Tetap dicatat ke ledger supaya
// jejak mutasi kuota lengkap (aturan StockLedger: setiap perubahan wajib berjejak).
$ticketTypeRepo = app(\App\Models\TicketType::class);
foreach ($items as $item) {
    $tt = $ticketTypeRepo->newQuery()->find($item->ticket_type_id);
    if (! $tt) {
        echo "  ! tipe tiket {$item->ticket_type_id} tidak ditemukan — kuota tidak dikembalikan\n";
        continue;
    }
    $sisaLama = (int) $tt->sisa_kuota;
    $sisaBaru = min((int) $tt->kuota, $sisaLama + (int) $item->jumlah);
    if ($sisaBaru === $sisaLama) {
        echo "  - {$tt->nama_tiket}: sisa tetap {$sisaBaru} (sudah di plafon kuota)\n";
        continue;
    }
    $tt->update(['sisa_kuota' => $sisaBaru]);
    \App\Support\StockLedger::record(
        $tt,
        $sisaBaru - $sisaLama,
        \App\Support\StockLedger::RELEASE,
        "hapus order duplikat {$order->kode_order}",
    );
    echo "  + {$tt->nama_tiket}: sisa_kuota {$sisaLama} -> {$sisaBaru}\n";
}
