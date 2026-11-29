<?php

namespace App\Http\Controllers\Api\Public;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\TicketType;
use App\Services\OrderService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Pembelian tiket addon.
 *
 * Aturannya: addon hanya boleh dibeli orang yang SUDAH punya tiket lunas di
 * event yang sama. Buktinya adalah kode pesanan induk. Tanpa aturan ini,
 * tiket addon jadi pintu belakang untuk membeli tiket murah tanpa tiket
 * utama — persis yang ingin dicegah fitur ini.
 *
 * Alur dua langkah supaya pembeli tidak perlu bayar dulu untuk tahu kodenya
 * salah:
 *   1. POST /addons/validate  → cek kode induk, kembalikan tiket addon yang
 *      boleh dibeli beserta harga & kuotanya.
 *   2. POST /addons           → buat pesanan addon yang tertaut ke induk.
 */
class AddonOrderController extends Controller
{
    /**
     * Validasi kode pesanan induk dan daftar addon yang tersedia.
     */
    public function validateCode(Request $request)
    {
        $data = $request->validate([
            'kode_order' => ['required', 'string'],
        ]);

        $induk = $this->findInduk(trim($data['kode_order']));

        if (! $induk) {
            throw ValidationException::withMessages([
                'kode_order' => 'Kode pesanan tidak ditemukan atau belum lunas.',
            ]);
        }

        $addons = TicketType::query()
            ->where('event_id', $induk->event_id)
            ->where('is_addon', true)
            ->where('status', 'aktif')
            ->orderBy('harga')
            ->get()
            ->map(fn (TicketType $t) => [
                'id' => $t->id,
                'nama_tiket' => $t->nama_tiket,
                'harga' => (float) $t->harga,
                'sisa_kuota' => (int) $t->sisa_kuota,
                'max_per_order' => (int) $t->max_per_order,
                'habis' => $t->sisa_kuota < 1,
            ])
            ->values()
            ->all();

        if (! $addons) {
            throw ValidationException::withMessages([
                'kode_order' => 'Event ini belum menyediakan tiket addon.',
            ]);
        }

        return response()->json([
            'data' => [
                'kode_order' => $induk->kode_order,
                'nama_pembeli' => $induk->nama_pembeli,
                // Email disamarkan: pembeli perlu mengenali pesanannya, tapi
                // halaman ini publik sehingga alamat lengkap tidak ditampilkan.
                'email' => $this->maskEmail($induk->email),
                'event' => [
                    'id' => $induk->event_id,
                    'nama_event' => $induk->event?->nama_event,
                ],
                'addons' => $addons,
            ],
        ]);
    }

    /**
     * Buat pesanan addon yang tertaut ke pesanan induk.
     */
    public function store(Request $request, OrderService $orders)
    {
        $data = $request->validate([
            'kode_order' => ['required', 'string'],
            'ticket_type_id' => ['required', 'integer'],
            'jumlah' => ['nullable', 'integer', 'min:1'],
            'nama' => ['required', 'string', 'max:120'],
            'email' => ['nullable', 'email'],
            'whatsapp' => ['nullable', 'string', 'max:30'],
        ]);

        $induk = $this->findInduk(trim($data['kode_order']));

        if (! $induk) {
            throw ValidationException::withMessages([
                'kode_order' => 'Kode pesanan tidak ditemukan atau belum lunas.',
            ]);
        }

        $addon = TicketType::query()
            ->where('event_id', $induk->event_id)
            ->where('is_addon', true)
            ->find($data['ticket_type_id']);

        if (! $addon) {
            throw ValidationException::withMessages([
                'ticket_type_id' => 'Tiket addon tidak tersedia untuk pesanan ini.',
            ]);
        }

        $order = $orders->createAddon($induk, $addon, [
            'nama' => $data['nama'],
            // Addon selalu memakai kontak pesanan induk supaya e-tiketnya
            // masuk ke kotak masuk yang sama — pembeli tidak perlu ingat
            // email kedua.
            'email' => $induk->email,
            'whatsapp' => $induk->whatsapp,
        ], (int) ($data['jumlah'] ?? 1));

        return response()->json(['data' => $order], 201);
    }

    /**
     * Pesanan induk yang sah: lunas, tiketnya belum dibatalkan semua, dan
     * bukan pesanan addon (addon tidak bisa jadi induk addon lain).
     */
    private function findInduk(string $kode): ?Order
    {
        $order = Order::query()
            ->whereRaw('UPPER(kode_order) = ?', [strtoupper($kode)])
            ->where('status', OrderStatus::PAID)
            ->with('event:id,nama_event')
            ->first();

        if (! $order || $order->isAddon() || $order->hasOnlyCancelledPasses()) {
            return null;
        }

        return $order;
    }

    private function maskEmail(?string $email): string
    {
        $email = (string) $email;
        $at = strpos($email, '@');

        if ($at === false || $at < 1) {
            return '—';
        }

        $nama = substr($email, 0, $at);
        $domain = substr($email, $at);

        $awal = substr($nama, 0, 2);
        $bintang = str_repeat('*', max(1, strlen($nama) - 2));

        return $awal.$bintang.$domain;
    }
}
