<?php

namespace App\Http\Controllers\Api\Public;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\TicketType;
use App\Services\OrderService;
use App\Services\PaymentManager;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Pembelian tiket addon.
 *
 * Aturannya: addon hanya boleh dibeli jika kode pesanan menunjukkan tiket utama
 * pasangannya di event yang sama sudah lunas dan masih berlaku. Tanpa aturan ini,
 * tiket addon jadi pintu belakang untuk membeli tiket murah tanpa tiket utama.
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
    public function validateCode(Request $request, OrderService $orders)
    {
        $data = $request->validate([
            'kode_order' => ['required', 'string'],
        ]);

        $induk = $this->findInduk(trim($data['kode_order']));

        if (! $induk) {
            throw ValidationException::withMessages([
                'kode_order' => 'Kode pesanan tidak memenuhi syarat addon: harus lunas dan memiliki total lebih dari Rp 0.',
            ]);
        }

        $addons = TicketType::query()
            ->where('event_id', $induk->event_id)
            ->where('is_addon', true)
            ->where('status', 'aktif')
            ->orderBy('harga')
            ->get()
            ->map(function (TicketType $t) use ($induk, $orders) {
                $jumlahMaks = $orders->maxAddonQuantityForOrder($induk, $t);
                if ($jumlahMaks < 1 || $t->sisa_kuota < 1) {
                    return null;
                }

                return [
                    'id' => $t->id,
                    'nama_tiket' => $t->nama_tiket,
                    'harga' => (float) $t->harga,
                    'sisa_kuota' => (int) $t->sisa_kuota,
                    'max_per_order' => (int) $t->max_per_order,
                    'jumlah_maks' => min($jumlahMaks, (int) $t->sisa_kuota),
                    'addon_for_ticket_type_id' => (int) $t->addon_for_ticket_type_id,
                    'main_ticket_name' => $t->addonForTicketType?->nama_tiket,
                ];
            })
            ->filter()
            ->values()
            ->all();

        if (! $addons) {
            throw ValidationException::withMessages([
                'kode_order' => 'Tidak ada addon yang tersedia untuk tiket utama pada pesanan ini.',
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
    public function store(Request $request, OrderService $orders, PaymentManager $payments)
    {
        $data = $request->validate([
            'kode_order' => ['required', 'string'],
            'ticket_type_id' => ['required', 'integer'],
            'jumlah' => ['nullable', 'integer', 'min:1'],
            'nama' => ['required', 'string', 'max:120'],
            'ticket_holders' => ['required', 'array', 'min:1'],
            'ticket_holders.*' => ['required', 'string', 'max:120'],
            'email' => ['nullable', 'email'],
            'whatsapp' => ['nullable', 'string', 'max:30'],
        ]);

        $induk = $this->findInduk(trim($data['kode_order']));

        if (! $induk) {
            throw ValidationException::withMessages([
                'kode_order' => 'Kode pesanan tidak memenuhi syarat addon: harus lunas dan memiliki total lebih dari Rp 0.',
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
            'email' => $induk->email,
            'whatsapp' => $induk->whatsapp,
            'ticket_holders' => $data['ticket_holders'],
        ], (int) ($data['jumlah'] ?? 1));

        if ((float) $order->total_harga <= 0) {
            $order->payments()->create([
                'jumlah' => 0,
                'status' => PaymentStatus::PENDING,
                'provider' => 'gratis',
                'metode' => 'gratis',
                'payload' => ['sumber' => 'addon_gratis'],
            ]);
            $order = $orders->markPaid($order, ['sumber' => 'addon_gratis'], 'gratis');

            return (new OrderResource($order))->response()->setStatusCode(201);
        }

        $created = $payments->createFor($order);
        if (! $created) {
            $orders->cancel($order);
            throw ValidationException::withMessages([
                'gateway' => 'Tidak ada metode pembayaran yang tersedia saat ini. Coba lagi nanti.',
            ]);
        }

        return (new OrderResource($order->fresh($orders->relations())))
            ->response()
            ->setStatusCode(201);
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
            ->where('total_harga', '>', 0)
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
