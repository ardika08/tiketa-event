<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\VoucherStatus;
use App\Enums\VoucherType;
use App\Models\Order;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithNontix;
use Tests\TestCase;

class AddonTicketTest extends TestCase
{
    use InteractsWithNontix, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('nontix.mayar.mode', 'fake');
        config()->set('nontix.mayar.callback_token', null);
    }

    private function makePaidOrder($event, $ticket, int $jumlah = 1): Order
    {
        Queue::fake();
        $kode = $this->postJson('/api/orders', [
            'event_id' => $event->id,
            'nama' => 'Sinta',
            'email' => 'sinta@mail.com',
            'whatsapp' => '08123456789',
            'items' => [['ticket_type_id' => $ticket->id, 'jumlah' => $jumlah]],
        ])->assertCreated()->json('data.kode_order');

        $this->getJson("/api/payments/{$kode}/fake")->assertOk();
        return Order::where('kode_order', $kode)->firstOrFail();
    }

    /**
     * Addon dibeli terpisah: tiket utama lunas dulu, lalu addon di kemudian hari.
     * Pesanan addon harus terhitung di Penjualan Tiket, Keuangan, dan Data Pembeli.
     */
    public function test_addon_order_appears_in_sales_finance_and_buyers(): void
    {
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);
        $tiketUtama = $this->createTicketType($event, ['harga' => 500000, 'kuota' => 100, 'sisa_kuota' => 100]);
        $tiketAddon = $this->createTicketType($event, [
            'nama_tiket' => 'Addon Pasangan',
            'harga' => 150000,
            'kuota' => 50,
            'sisa_kuota' => 50,
            'is_addon' => true,
            'sembunyi' => true,
        ]);

        // 1. Pesanan utama: 1 tiket Rp500rb, lunas.
        $orderUtama = $this->makePaidOrder($event, $tiketUtama, 1);
        $this->assertSame(500000.0, (float) $orderUtama->total_harga);

        // 2. Pesanan addon: dibeli terpisah, ditautkan ke order utama.
        // Addon lunas langsung karena ini simulasi pembayaran.
        $orderAddon = Order::create([
            'event_id' => $event->id,
            'addon_dari_order_id' => $orderUtama->id,
            'nama_pembeli' => 'Sinta',
            'email' => 'sinta@mail.com',
            'whatsapp' => '08123456789',
            'subtotal' => 150000,
            'diskon' => 0,
            'total_harga' => 150000,
            'biaya_layanan' => 2000,
            'status' => OrderStatus::PAID,
            'paid_at' => now(),
            'sumber' => Order::SUMBER_ONLINE,
        ]);
        $orderAddon->items()->create([
            'ticket_type_id' => $tiketAddon->id,
            'jumlah' => 1,
            'harga_satuan' => 150000,
            'subtotal' => 150000,
        ]);
        $tiketAddon->decrement('sisa_kuota', 1);
        $this->generateTicketsForOrder($orderAddon);

        Sanctum::actingAs($user);

        // ── Penjualan Tiket ──────────────────────────────────────────────
        // Tiket utama dan addon muncul sebagai baris terpisah dengan pendapatannya.
        $sales = $this->getJson('/api/partner/sales')->assertOk();
        $salesData = collect($sales->json('data'));

        $rowUtama = $salesData->firstWhere('id', $tiketUtama->id);
        $this->assertNotNull($rowUtama);
        $this->assertSame(1, $rowUtama['terjual']);
        $this->assertSame(500000.0, (float) $rowUtama['pendapatan']);

        $rowAddon = $salesData->firstWhere('id', $tiketAddon->id);
        $this->assertNotNull($rowAddon);
        $this->assertSame(1, $rowAddon['terjual']);
        $this->assertSame(150000.0, (float) $rowAddon['pendapatan']);

        // Total pendapatan = 500rb + 150rb = 650rb.
        $sales->assertJsonPath('summary.total_pendapatan', 650000);

        // ── Keuangan ─────────────────────────────────────────────────────
        // Pendapatan kotor harus sama dengan Penjualan Tiket.
        $this->getJson('/api/partner/finance')
            ->assertOk()
            ->assertJsonPath('summary.pendapatan_kotor', $sales->json('summary.total_pendapatan'))
            ->assertJsonPath('summary.biaya_layanan', 4000) // 2 tiket × Rp2.000
            ->assertJsonPath('summary.pendapatan_bersih', 646000);

        // ── Data Pembeli ─────────────────────────────────────────────────
        // Pesanan addon muncul sebagai baris dengan tanda "Addon dari NTX-XXXX".
        $buyers = $this->getJson('/api/partner/buyers')->assertOk();
        $buyerRows = collect($buyers->json('data'));

        $addonRow = $buyerRows->firstWhere('kode_order', $orderAddon->kode_order);
        $this->assertNotNull($addonRow);
        $this->assertTrue($addonRow['is_addon']);
        $this->assertSame($orderUtama->kode_order, $addonRow['addon_dari_kode']);
    }

    /**
     * Pengaman: addon TIDAK boleh dibeli lewat checkout biasa. Tanpa ini,
     * siapa pun bisa membeli tiket Rp150rb tanpa pernah punya tiket utama —
     * persis celah yang ingin ditutup fitur addon.
     */
    public function test_addon_cannot_be_bought_through_regular_checkout(): void
    {
        Queue::fake();
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);
        $tiketUtama = $this->createTicketType($event, ['harga' => 500000, 'kuota' => 100, 'sisa_kuota' => 100]);
        $tiketAddon = $this->createTicketType($event, [
            'nama_tiket' => 'Addon Pasangan',
            'harga' => 150000,
            'kuota' => 50,
            'sisa_kuota' => 50,
            'is_addon' => true,
        ]);

        // 1. Checkout yang hanya berisi addon -> ditolak.
        $this->postJson('/api/orders', [
            'event_id' => $event->id,
            'nama' => 'Orang Iseng',
            'email' => 'iseng@mail.com',
            'whatsapp' => '0812',
            'items' => [['ticket_type_id' => $tiketAddon->id, 'jumlah' => 1]],
        ])->assertStatus(422)->assertJsonValidationErrors('items');

        // 2. Addon dicampur tiket utama di checkout biasa -> juga ditolak.
        $this->postJson('/api/orders', [
            'event_id' => $event->id,
            'nama' => 'Orang Iseng',
            'email' => 'iseng@mail.com',
            'whatsapp' => '0812',
            'items' => [
                ['ticket_type_id' => $tiketUtama->id, 'jumlah' => 1],
                ['ticket_type_id' => $tiketAddon->id, 'jumlah' => 1],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors('items');

        // 3. Addon tidak muncul di daftar tiket publik event.
        $publik = $this->getJson("/api/events/{$event->slug}")->assertOk();
        $ids = collect($publik->json('data.tiket'))->pluck('id');
        $this->assertTrue($ids->contains($tiketUtama->id), 'tiket utama tetap tampil');
        $this->assertFalse($ids->contains($tiketAddon->id), 'addon tidak boleh tampil di publik');
    }

    /**
     * Alur addon lengkap: validasi kode induk, lalu beli addon.
     * Addon harus tertaut ke induk dan tiketnya terbit.
     */
    public function test_buyer_can_buy_addon_using_parent_order_code(): void
    {
        Queue::fake();
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);
        $tiketUtama = $this->createTicketType($event, ['harga' => 500000, 'kuota' => 100, 'sisa_kuota' => 100]);
        $this->createTicketType($event, [
            'nama_tiket' => 'Addon Pasangan',
            'harga' => 150000,
            'kuota' => 20,
            'sisa_kuota' => 20,
            'is_addon' => true,
        ]);

        $induk = $this->makePaidOrder($event, $tiketUtama, 1);

        // 1. Validasi kode induk → daftar addon tersedia.
        $val = $this->postJson('/api/addons/validate', ['kode_order' => strtolower($induk->kode_order)])
            ->assertOk();

        $this->assertSame($induk->kode_order, $val->json('data.kode_order'));
        // Email disamarkan, bukan ditampilkan utuh.
        $this->assertStringContainsString('*', $val->json('data.email'));
        $this->assertNotSame('sinta@mail.com', $val->json('data.email'));

        $addonId = $val->json('data.addons.0.id');
        $this->assertSame(150000, $val->json('data.addons.0.harga'));

        // 2. Beli addon → pesanan baru tertaut ke induk.
        $beli = $this->postJson('/api/addons', [
            'kode_order' => $induk->kode_order,
            'ticket_type_id' => $addonId,
            'nama' => 'Suami Sinta',
        ])->assertCreated();

        $orderAddon = Order::where('kode_order', $beli->json('data.kode_order'))->firstOrFail();
        $this->assertSame($induk->id, $orderAddon->addon_dari_order_id);
        $this->assertSame(150000.0, (float) $orderAddon->total_harga);
        // Addon langsung lunas + tiket terbit, karena pembeli sudah bayar.
        $this->assertSame(OrderStatus::PAID, $orderAddon->status);
        $this->assertSame(1, $orderAddon->tickets()->count());
        // Email addon mengikuti induk supaya e-tiket masuk kotak masuk yang sama.
        $this->assertSame('sinta@mail.com', $orderAddon->email);

        // Kuota addon berkurang.
        $this->assertSame(19, $addonId ? \App\Models\TicketType::find($addonId)->sisa_kuota : 0);
    }

    /**
     * Pengaman: kode pesanan yang belum lunas atau tidak ada harus ditolak.
     */
    public function test_addon_rejects_unpaid_or_unknown_parent_order(): void
    {
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);
        $tiketUtama = $this->createTicketType($event, ['harga' => 500000, 'kuota' => 100, 'sisa_kuota' => 100]);
        $this->createTicketType($event, [
            'nama_tiket' => 'Addon Pasangan',
            'harga' => 150000,
            'kuota' => 20,
            'sisa_kuota' => 20,
            'is_addon' => true,
        ]);

        // Pesanan pending (belum dibayar) tidak boleh jadi induk addon.
        Queue::fake();
        $kodePending = $this->postJson('/api/orders', [
            'event_id' => $event->id,
            'nama' => 'Belum Bayar',
            'email' => 'pending@mail.com',
            'whatsapp' => '0812',
            'items' => [['ticket_type_id' => $tiketUtama->id, 'jumlah' => 1]],
        ])->json('data.kode_order');

        $this->postJson('/api/addons/validate', ['kode_order' => $kodePending])
            ->assertStatus(422)
            ->assertJsonValidationErrors('kode_order');

        $this->postJson('/api/addons/validate', ['kode_order' => 'NTX-TIDAKADA'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('kode_order');
    }

    private function generateTicketsForOrder(Order $order): void
    {
        foreach ($order->items as $item) {
            for ($i = 0; $i < $item->jumlah; $i++) {
                $order->tickets()->create([
                    'ticket_type_id' => $item->ticket_type_id,
                    'kode_tiket' => 'TKT-'.strtoupper(\Illuminate\Support\Str::random(8)),
                    'status_kehadiran' => 'belum_hadir',
                ]);
            }
        }
    }
}
