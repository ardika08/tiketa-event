<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\EventSession;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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

    public function test_partner_can_attach_an_addon_to_one_primary_ticket_type(): void
    {
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);
        $ticket = $this->createTicketType($event, ['nama_tiket' => 'Reguler']);
        $session = EventSession::create([
            'event_id' => $event->id,
            'label' => 'Day 1',
            'nama_session' => 'Hari Pertama',
            'tanggal_mulai' => now()->addDays(3),
            'urutan' => 1,
            'status' => 'aktif',
        ]);
        $ticket->sessions()->attach($session->id);
        Sanctum::actingAs($user);

        $this->postJson('/api/partner/ticket-types', [
            'event_id' => $event->id,
            'nama_tiket' => 'Addon Pasangan',
            'harga' => 150000,
            'kuota' => 20,
            'max_per_order' => 2,
            'is_addon' => true,
            'addon_for_ticket_type_id' => $ticket->id,
            'session_ids' => [$session->id],
        ])->assertCreated()
            ->assertJsonPath('data.is_addon', true)
            ->assertJsonPath('data.addon_for_ticket_type_id', $ticket->id);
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
            'addon_for_ticket_type_id' => $tiketUtama->id,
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
     * Addon boleh dicheckout bersama tiket utama pasangannya, tetapi tidak
     * boleh dibeli sendiri atau ditempelkan ke jenis tiket yang berbeda.
     */
    public function test_addon_can_be_bought_in_checkout_only_with_its_matching_primary_ticket(): void
    {
        Queue::fake();
        [, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);
        $tiketUtama = $this->createTicketType($event, ['harga' => 500000, 'kuota' => 100, 'sisa_kuota' => 100]);
        $tiketUtamaLain = $this->createTicketType($event, ['nama_tiket' => 'VIP', 'harga' => 900000]);
        $tiketAddon = $this->createTicketType($event, [
            'nama_tiket' => 'Addon Peserta Tambahan',
            'harga' => 150000,
            'kuota' => 50,
            'sisa_kuota' => 50,
            'max_per_order' => 2,
            'is_addon' => true,
            'addon_for_ticket_type_id' => $tiketUtama->id,
        ]);

        $buyer = ['event_id' => $event->id, 'nama' => 'Sinta', 'email' => 'sinta@mail.com', 'whatsapp' => '08123456789'];

        $this->postJson('/api/orders', $buyer + [
            'items' => [['ticket_type_id' => $tiketAddon->id, 'jumlah' => 1]],
        ])->assertStatus(422)->assertJsonValidationErrors('items');

        $this->postJson('/api/orders', $buyer + [
            'items' => [
                ['ticket_type_id' => $tiketUtamaLain->id, 'jumlah' => 1],
                ['ticket_type_id' => $tiketAddon->id, 'jumlah' => 1],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors('items');

        $this->postJson('/api/orders', $buyer + [
            'items' => [
                ['ticket_type_id' => $tiketUtama->id, 'jumlah' => 1],
                ['ticket_type_id' => $tiketAddon->id, 'jumlah' => 2],
            ],
            'form_data' => ['ticket_holders' => [$tiketAddon->id => ['Dewi']]],
        ])->assertStatus(422)->assertJsonValidationErrors("form_data.ticket_holders.{$tiketAddon->id}");

        $checkout = $this->postJson('/api/orders', $buyer + [
            'items' => [
                ['ticket_type_id' => $tiketUtama->id, 'jumlah' => 1],
                ['ticket_type_id' => $tiketAddon->id, 'jumlah' => 2],
            ],
            'form_data' => ['ticket_holders' => [$tiketAddon->id => ['Dewi', 'Rani']]],
        ])->assertCreated()
            ->assertJsonPath('data.status', OrderStatus::PENDING->value)
            ->assertJsonPath('data.subtotal', 800000);

        $this->assertCount(2, $checkout->json('data.items'));
        $orderCode = $checkout->json('data.kode_order');
        $this->getJson("/api/payments/{$orderCode}/fake")->assertOk();
        $order = Order::where('kode_order', $orderCode)->firstOrFail();
        $addonTickets = $order->tickets()->where('ticket_type_id', $tiketAddon->id)->with('passes')->orderBy('id')->get();
        $this->assertSame(['Dewi', 'Rani'], $addonTickets->pluck('nama_pemegang')->all());
        $this->assertSame(2, $addonTickets->flatMap(fn ($ticket) => $ticket->passes)->pluck('kode_qr')->unique()->count());
        $this->assertSame(3, $order->tickets()->count());

        $public = $this->getJson("/api/events/{$event->slug}")->assertOk();
        $this->assertFalse(collect($public->json('data.tiket'))->pluck('id')->contains($tiketAddon->id));
        $this->assertSame($tiketAddon->id, $public->json('data.addons.0.id'));
        $this->assertSame($tiketUtama->id, $public->json('data.addons.0.addon_for_ticket_type_id'));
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
        $tiketAddon = $this->createTicketType($event, [
            'nama_tiket' => 'Addon Pasangan',
            'harga' => 150000,
            'kuota' => 20,
            'sisa_kuota' => 20,
            'max_per_order' => 2,
            'is_addon' => true,
            'addon_for_ticket_type_id' => $tiketUtama->id,
        ]);

        $induk = $this->makePaidOrder($event, $tiketUtama, 1);

        $otherTicket = $this->createTicketType($event, ['nama_tiket' => 'VIP']);
        $otherOrder = $this->makePaidOrder($event, $otherTicket, 1);
        $this->postJson('/api/addons/validate', ['kode_order' => $otherOrder->kode_order])
            ->assertStatus(422)
            ->assertJsonValidationErrors('kode_order');

        // 1. Validasi kode induk → addon hanya muncul jika tiket pasangan ada di order.
        $val = $this->postJson('/api/addons/validate', ['kode_order' => strtolower($induk->kode_order)])
            ->assertOk();

        $this->assertSame($induk->kode_order, $val->json('data.kode_order'));
        // Email disamarkan, bukan ditampilkan utuh.
        $this->assertStringContainsString('*', $val->json('data.email'));
        $this->assertNotSame('sinta@mail.com', $val->json('data.email'));

        $addonId = $val->json('data.addons.0.id');
        $this->assertSame(150000, $val->json('data.addons.0.harga'));
        $this->assertSame(2, $val->json('data.addons.0.jumlah_maks'));

        $this->postJson('/api/addons', [
            'kode_order' => $induk->kode_order,
            'ticket_type_id' => $addonId,
            'jumlah' => 2,
            'nama' => 'Sinta',
            'ticket_holders' => ['Dewi'],
        ])->assertStatus(422)->assertJsonValidationErrors('ticket_holders');

        $beli = $this->postJson('/api/addons', [
            'kode_order' => $induk->kode_order,
            'ticket_type_id' => $addonId,
            'jumlah' => 2,
            'nama' => 'Sinta',
            'ticket_holders' => ['Dewi', 'Rani'],
        ])->assertCreated()
            ->assertJsonPath('data.status', OrderStatus::PENDING->value);

        $orderAddon = Order::where('kode_order', $beli->json('data.kode_order'))->firstOrFail();
        $this->assertSame($induk->id, $orderAddon->addon_dari_order_id);
        $this->assertSame(300000.0, (float) $orderAddon->total_harga);
        $this->assertSame(0, $orderAddon->tickets()->count(), 'tiket tidak terbit sebelum pembayaran dikonfirmasi');
        $this->assertNotEmpty($beli->json('data.payment_provider'));
        $this->assertSame('sinta@mail.com', $orderAddon->email);

        // Pembayaran simulasi mengikuti endpoint fake yang sama dengan checkout umum.
        $this->getJson("/api/payments/{$orderAddon->kode_order}/fake")->assertOk();
        $orderAddon->refresh();
        $this->assertSame(OrderStatus::PAID, $orderAddon->status);
        $addonTickets = $orderAddon->tickets()->with('passes')->orderBy('id')->get();
        $this->assertSame(['Dewi', 'Rani'], $addonTickets->pluck('nama_pemegang')->all());
        $this->assertSame(2, $addonTickets->flatMap(fn ($ticket) => $ticket->passes)->pluck('kode_qr')->unique()->count());
        $this->assertSame(2, $orderAddon->tickets()->count());
        $this->assertSame(18, $tiketAddon->fresh()->sisa_kuota);
    }

    /**
     * Pengaman: kode pesanan yang belum lunas atau tidak ada harus ditolak.
     */
    public function test_addon_rejects_unpaid_or_unknown_parent_order(): void
    {
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);
        $tiketUtama = $this->createTicketType($event, ['harga' => 500000, 'kuota' => 100, 'sisa_kuota' => 100]);
        $tiketAddon = $this->createTicketType($event, [
            'nama_tiket' => 'Addon Pasangan',
            'harga' => 150000,
            'kuota' => 20,
            'sisa_kuota' => 20,
            'max_per_order' => 2,
            'is_addon' => true,
            'addon_for_ticket_type_id' => $tiketUtama->id,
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

    public function test_zero_total_paid_parent_order_cannot_purchase_addon(): void
    {
        Queue::fake();
        [, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);
        $tiketUtamaGratis = $this->createTicketType($event, [
            'nama_tiket' => 'Tiket Gratis',
            'harga' => 0,
            'kuota' => 10,
            'sisa_kuota' => 10,
        ]);
        $tiketAddon = $this->createTicketType($event, [
            'nama_tiket' => 'Addon Peserta',
            'harga' => 150000,
            'kuota' => 10,
            'sisa_kuota' => 10,
            'is_addon' => true,
            'addon_for_ticket_type_id' => $tiketUtamaGratis->id,
        ]);

        $kodeGratis = $this->postJson('/api/orders', [
            'event_id' => $event->id,
            'nama' => 'Budi',
            'email' => 'budi@mail.com',
            'whatsapp' => '08123456789',
            'items' => [['ticket_type_id' => $tiketUtamaGratis->id, 'jumlah' => 1]],
        ])->assertCreated()->json('data.kode_order');
        $orderGratis = Order::where('kode_order', $kodeGratis)->firstOrFail();

        $this->assertSame(OrderStatus::PAID, $orderGratis->status);
        $this->assertSame(0.0, (float) $orderGratis->total_harga);
        $this->assertSame(0, app(OrderService::class)->maxAddonQuantityForOrder($orderGratis, $tiketAddon));
        $pesanSyaratAddon = 'Masukkan kode pesanan tiket utama berbayar yang sudah lunas untuk membeli addon.';

        $this->postJson('/api/addons', [
            'kode_order' => $kodeGratis,
            'ticket_type_id' => $tiketAddon->id,
            'jumlah' => 1,
            'nama' => 'Budi',
            'ticket_holders' => ['Dewi'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors('kode_order')
            ->assertJsonPath('errors.kode_order.0', $pesanSyaratAddon);

        $this->postJson('/api/addons/validate', ['kode_order' => $kodeGratis])
            ->assertStatus(422)
            ->assertJsonValidationErrors('kode_order')
            ->assertJsonPath('errors.kode_order.0', $pesanSyaratAddon);

        $this->assertSame(0, $orderGratis->addonOrders()->count());
        $this->assertSame(10, $tiketAddon->fresh()->sisa_kuota);
    }

    private function generateTicketsForOrder(Order $order): void
    {
        foreach ($order->items as $item) {
            for ($i = 0; $i < $item->jumlah; $i++) {
                $order->tickets()->create([
                    'ticket_type_id' => $item->ticket_type_id,
                    'kode_tiket' => 'TKT-'.strtoupper(Str::random(8)),
                    'status_kehadiran' => 'belum_hadir',
                ]);
            }
        }
    }
}
