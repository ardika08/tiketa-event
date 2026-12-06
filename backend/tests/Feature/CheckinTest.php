<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\Checkin;
use App\Models\Gate;
use App\Models\Order;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithNontix;
use Tests\TestCase;

class CheckinTest extends TestCase
{
    use InteractsWithNontix, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('nontix.mayar.mode', 'fake');
        config()->set('nontix.mayar.callback_token', null);
    }

    public function test_scan_validates_per_session_and_reports_attendance(): void
    {
        Queue::fake();
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);

        $day1 = $event->sessions()->create(['label' => 'Day 1', 'nama_session' => 'Pembuka', 'urutan' => 1, 'kapasitas' => 100]);
        $day2 = $event->sessions()->create(['label' => 'Day 2', 'nama_session' => 'Puncak', 'urutan' => 2, 'kapasitas' => 100]);
        $bundle = $this->createTicketType($event, ['nama_tiket' => '2-Day Pass', 'harga' => 180000, 'kuota' => 5, 'sisa_kuota' => 5], [$day1->id, $day2->id]);
        $gate = $organizer->gates()->create(['nama_gate' => 'Gate A', 'status' => 'aktif']);

        $kode = $this->postJson('/api/orders', [
            'event_id' => $event->id,
            'nama' => 'Budi',
            'email' => 'budi@mail.com',
            'whatsapp' => '08123456789',
            'items' => [['ticket_type_id' => $bundle->id, 'jumlah' => 1]],
        ])->json('data.kode_order');

        $this->getJson("/api/payments/{$kode}/fake")->assertOk();

        $order = Order::where('kode_order', $kode)->with('tickets.passes')->firstOrFail();
        $ticket = $order->tickets->first();
        $day1Pass = $ticket->passes->firstWhere('event_session_id', $day1->id);
        $day2Pass = $ticket->passes->firstWhere('event_session_id', $day2->id);

        Sanctum::actingAs($user);

        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id, 'session_id' => $day1->id,
            'kode_qr' => $day1Pass->kode_qr, 'gate_id' => $gate->id,
        ])->assertOk()->assertJsonPath('status', 'valid');

        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id, 'session_id' => $day1->id, 'kode_qr' => $day1Pass->kode_qr,
        ])->assertJsonPath('status', 'used');

        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id, 'session_id' => $day1->id, 'kode_qr' => $day2Pass->kode_qr,
        ])->assertJsonPath('status', 'wrong_session');

        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id, 'session_id' => $day1->id, 'kode_qr' => 'XXXX-XXXX-XXXX',
        ])->assertJsonPath('status', 'invalid');

        $this->assertDatabaseHas('checkins', ['kode_qr' => $day1Pass->kode_qr, 'status' => 'berhasil']);

        $this->getJson("/api/partner/attendance?event_id={$event->id}")
            ->assertOk()
            ->assertJsonStructure(['sessions', 'kategori', 'checkins']);
    }

    public function test_attendance_reports_per_category_breakdown(): void
    {
        Queue::fake();
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);

        $day1 = $event->sessions()->create(['label' => 'Day 1', 'nama_session' => 'Pembuka', 'urutan' => 1, 'kapasitas' => 100]);
        $day2 = $event->sessions()->create(['label' => 'Day 2', 'nama_session' => 'Puncak', 'urutan' => 2, 'kapasitas' => 100]);

        $reguler = $this->createTicketType($event, ['nama_tiket' => 'Reguler', 'harga' => 100000, 'kuota' => 5, 'sisa_kuota' => 5], [$day1->id]);
        $bundle = $this->createTicketType($event, ['nama_tiket' => '2-Day Pass', 'harga' => 180000, 'kuota' => 5, 'sisa_kuota' => 5], [$day1->id, $day2->id]);
        // Kategori tanpa penjualan: tetap harus terkirim dengan angka 0.
        $this->createTicketType($event, ['nama_tiket' => 'VIP', 'harga' => 300000, 'kuota' => 3, 'sisa_kuota' => 3], [$day1->id]);

        $kode = $this->postJson('/api/orders', [
            'event_id' => $event->id,
            'nama' => 'Budi',
            'email' => 'budi@mail.com',
            'whatsapp' => '08123456789',
            'items' => [
                ['ticket_type_id' => $reguler->id, 'jumlah' => 2],
                ['ticket_type_id' => $bundle->id, 'jumlah' => 1],
            ],
        ])->json('data.kode_order');

        $this->getJson("/api/payments/{$kode}/fake")->assertOk();

        $order = Order::where('kode_order', $kode)->with('tickets.passes')->firstOrFail();
        $regulerPass = $order->tickets
            ->firstWhere('ticket_type_id', $reguler->id)
            ->passes
            ->firstWhere('event_session_id', $day1->id);

        Sanctum::actingAs($user);

        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id, 'session_id' => $day1->id, 'kode_qr' => $regulerPass->kode_qr,
        ])->assertJsonPath('status', 'valid');

        $laporan = $this->getJson("/api/partner/attendance?event_id={$event->id}")
            ->assertOk()
            ->assertJsonPath('checkins.0.ticket_type_id', $reguler->id)
            ->assertJsonPath('checkins.0.nama_tiket', 'Reguler');
        $kategori = collect($laporan->json('kategori'))->keyBy('nama_tiket');
        $this->assertSame([$day1->id], $kategori['VIP']['session_ids']);

        // Reguler: 2 tiket terjual, 1 sudah check-in.
        $this->assertSame(2, $kategori['Reguler']['total_pass']);
        $this->assertSame(1, $kategori['Reguler']['total_hadir']);
        $this->assertSame(50, $kategori['Reguler']['persentase']);

        // 2-Day Pass: 1 tiket = 1 pass per sesi, jadi 2 pass, belum ada yang hadir.
        $this->assertSame(2, $kategori['2-Day Pass']['total_pass']);
        $this->assertSame(0, $kategori['2-Day Pass']['total_hadir']);
        $this->assertSame(1, $kategori['2-Day Pass']['per_sesi'][(string) $day1->id]['total_pass']);
        $this->assertSame(1, $kategori['2-Day Pass']['per_sesi'][(string) $day2->id]['total_pass']);

        // Kategori tanpa penjualan tidak boleh hilang dari daftar.
        $this->assertSame(0, $kategori['VIP']['total_pass']);
        $this->assertSame(0, $kategori['VIP']['persentase']);

        // Total per kategori harus sama dengan total pass yang dipakai kartu statistik.
        $this->assertSame(4, $kategori->sum('total_pass'));
    }

    /**
     * Gelombang jam masuk per kategori: sebelum jam ditolak, di dalam jam lolos,
     * setelah jam ditolak — semuanya tanpa perlu petugas memilih apa pun.
     */
    public function test_scan_enforces_entry_window_per_ticket_category(): void
    {
        Queue::fake();
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);

        $day1 = $event->sessions()->create(['label' => 'Day 1', 'nama_session' => 'Pembuka', 'urutan' => 1, 'kapasitas' => 100]);
        $baby = $this->createTicketType($event, [
            'nama_tiket' => 'Baby Shower',
            'kuota' => 5,
            'sisa_kuota' => 5,
            'jam_masuk_mulai' => '08:00',
            'jam_masuk_selesai' => '10:00',
        ], [$day1->id]);

        $kode = $this->postJson('/api/orders', [
            'event_id' => $event->id,
            'nama' => 'Budi',
            'email' => 'budi@mail.com',
            'whatsapp' => '08123456789',
            'items' => [['ticket_type_id' => $baby->id, 'jumlah' => 2]],
        ])->json('data.kode_order');

        $this->getJson("/api/payments/{$kode}/fake")->assertOk();

        $passes = Order::where('kode_order', $kode)->with('tickets.passes')->firstOrFail()
            ->tickets->flatMap->passes->values();

        Sanctum::actingAs($user);

        // 07:12 — tiket Baby Shower (08:00–10:00) belum boleh masuk.
        $this->travelTo(Carbon::parse('2026-11-15 07:12:00'));

        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id, 'session_id' => $day1->id, 'kode_qr' => $passes[0]->kode_qr,
        ])->assertOk()
            ->assertJsonPath('status', 'not_open')
            ->assertJsonPath('ticket.nama_tiket', 'Baby Shower')
            ->assertJsonPath('ticket.jam_masuk_mulai', '08:00')
            ->assertJsonPath('ticket.jam_masuk_selesai', '10:00');

        // 09:00 — di dalam jendela jam: lolos.
        $this->travelTo(Carbon::parse('2026-11-15 09:00:00'));

        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id, 'session_id' => $day1->id, 'kode_qr' => $passes[0]->kode_qr,
        ])->assertOk()->assertJsonPath('status', 'valid');

        // 11:00 — jendela sudah tutup: ditolak walau tiket ini belum pernah dipakai.
        $this->travelTo(Carbon::parse('2026-11-15 11:00:00'));

        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id, 'session_id' => $day1->id, 'kode_qr' => $passes[1]->kode_qr,
        ])->assertOk()->assertJsonPath('status', 'closed');

        // Penolakan tetap tercatat untuk audit.
        $this->assertSame(2, \App\Models\Checkin::where('status', 'gagal')->count());
    }

    /** Kategori tanpa jam masuk tidak dibatasi jam sama sekali (tiket lama aman). */
    public function test_scan_allows_category_without_entry_window(): void
    {
        Queue::fake();
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);

        $day1 = $event->sessions()->create(['label' => 'Day 1', 'nama_session' => 'Pembuka', 'urutan' => 1, 'kapasitas' => 100]);
        $reguler = $this->createTicketType($event, ['nama_tiket' => 'Reguler', 'kuota' => 5, 'sisa_kuota' => 5], [$day1->id]);

        $kode = $this->postJson('/api/orders', [
            'event_id' => $event->id,
            'nama' => 'Budi',
            'email' => 'budi@mail.com',
            'whatsapp' => '08123456789',
            'items' => [['ticket_type_id' => $reguler->id, 'jumlah' => 1]],
        ])->json('data.kode_order');

        $this->getJson("/api/payments/{$kode}/fake")->assertOk();

        $pass = Order::where('kode_order', $kode)->with('tickets.passes')->firstOrFail()
            ->tickets->first()->passes->first();

        Sanctum::actingAs($user);

        // Jam 03:00 — kalau kategori punya jam masuk, ini pasti ditolak.
        $this->travelTo(Carbon::parse('2026-11-15 03:00:00'));

        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id, 'session_id' => $day1->id, 'kode_qr' => $pass->kode_qr,
        ])->assertOk()->assertJsonPath('status', 'valid');
    }

    /**
     * Sesi diambil dari QR, bukan dari pilihan petugas. Halaman scan tidak lagi
     * mengirim session_id, dan sesi yang tercatat harus sesi milik QR itu.
     */
    public function test_scan_takes_session_from_qr_without_manual_selection(): void
    {
        Queue::fake();
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);

        $day1 = $event->sessions()->create([
            'label' => 'Day 1', 'nama_session' => 'Pembuka', 'urutan' => 1, 'kapasitas' => 100,
            'tanggal_mulai' => Carbon::parse('2026-11-15 08:00:00'),
            'tanggal_selesai' => Carbon::parse('2026-11-15 20:00:00'),
        ]);
        $reguler = $this->createTicketType($event, ['nama_tiket' => 'Reguler', 'kuota' => 5, 'sisa_kuota' => 5], [$day1->id]);

        $kode = $this->postJson('/api/orders', [
            'event_id' => $event->id,
            'nama' => 'Budi',
            'email' => 'budi@mail.com',
            'whatsapp' => '08123456789',
            'items' => [['ticket_type_id' => $reguler->id, 'jumlah' => 1]],
        ])->json('data.kode_order');

        $this->getJson("/api/payments/{$kode}/fake")->assertOk();

        $pass = Order::where('kode_order', $kode)->with('tickets.passes')->firstOrFail()
            ->tickets->first()->passes->first();

        Sanctum::actingAs($user);
        $this->travelTo(Carbon::parse('2026-11-15 09:00:00'));

        // session_id SENGAJA tidak dikirim.
        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id, 'kode_qr' => $pass->kode_qr,
        ])->assertOk()
            ->assertJsonPath('status', 'valid')
            ->assertJsonPath('ticket.sesi_label', 'Day 1');

        $this->assertDatabaseHas('checkins', [
            'kode_qr' => $pass->kode_qr,
            'status' => 'berhasil',
            'event_session_id' => $day1->id,
        ]);
    }

    /**
     * Kunci hari otomatis: tiket Day 2 yang dipindai di hari Day 1 ditolak dengan
     * alasan yang jelas (sesinya belum dibuka), bukan "QR bukan untuk sesi ini".
     */
    public function test_scan_rejects_ticket_belonging_to_another_day(): void
    {
        Queue::fake();
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);

        $day1 = $event->sessions()->create([
            'label' => 'Day 1', 'nama_session' => 'Pembuka', 'urutan' => 1, 'kapasitas' => 100,
            'tanggal_mulai' => Carbon::parse('2026-11-15 08:00:00'),
            'tanggal_selesai' => Carbon::parse('2026-11-15 20:00:00'),
        ]);
        $day2 = $event->sessions()->create([
            'label' => 'Day 2', 'nama_session' => 'Puncak', 'urutan' => 2, 'kapasitas' => 100,
            'tanggal_mulai' => Carbon::parse('2026-11-16 08:00:00'),
            'tanggal_selesai' => Carbon::parse('2026-11-16 20:00:00'),
        ]);

        $bundle = $this->createTicketType($event, [
            'nama_tiket' => '2-Day Pass', 'harga' => 180000, 'kuota' => 5, 'sisa_kuota' => 5,
        ], [$day1->id, $day2->id]);

        $kode = $this->postJson('/api/orders', [
            'event_id' => $event->id,
            'nama' => 'Budi',
            'email' => 'budi@mail.com',
            'whatsapp' => '08123456789',
            'items' => [['ticket_type_id' => $bundle->id, 'jumlah' => 1]],
        ])->json('data.kode_order');

        $this->getJson("/api/payments/{$kode}/fake")->assertOk();

        $ticket = Order::where('kode_order', $kode)->with('tickets.passes')->firstOrFail()->tickets->first();
        $day1Pass = $ticket->passes->firstWhere('event_session_id', $day1->id);
        $day2Pass = $ticket->passes->firstWhere('event_session_id', $day2->id);

        Sanctum::actingAs($user);
        $this->travelTo(Carbon::parse('2026-11-15 09:00:00'));

        $tolak = $this->postJson('/api/partner/scan', [
            'event_id' => $event->id, 'kode_qr' => $day2Pass->kode_qr,
        ])->assertOk()->assertJsonPath('status', 'not_open');

        $this->assertStringContainsString('Day 2', $tolak->json('message'));

        // Tiket Day 1 di hari Day 1 tetap lolos walau session_id tidak dikirim.
        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id, 'kode_qr' => $day1Pass->kode_qr,
        ])->assertOk()->assertJsonPath('status', 'valid');
    }

    /**
     * Panel gelombang di halaman scan: sesi berjalan terpilih otomatis dan tiap
     * kategori melaporkan status jam masuknya sendiri.
     */
    public function test_scan_schedule_endpoint_reports_waves_and_auto_session(): void
    {
        Queue::fake();
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);

        $day1 = $event->sessions()->create([
            'label' => 'Day 1', 'nama_session' => 'Pembuka', 'urutan' => 1, 'kapasitas' => 100,
            'tanggal_mulai' => Carbon::parse('2026-11-15 08:00:00'),
            'tanggal_selesai' => Carbon::parse('2026-11-15 20:00:00'),
        ]);
        $day2 = $event->sessions()->create([
            'label' => 'Day 2', 'nama_session' => 'Puncak', 'urutan' => 2, 'kapasitas' => 100,
            'tanggal_mulai' => Carbon::parse('2026-11-16 08:00:00'),
            'tanggal_selesai' => Carbon::parse('2026-11-16 20:00:00'),
        ]);

        $baby = $this->createTicketType($event, [
            'nama_tiket' => 'Baby Shower', 'kuota' => 5, 'sisa_kuota' => 5,
            'jam_masuk_mulai' => '08:00', 'jam_masuk_selesai' => '10:00',
        ], [$day1->id]);
        $reguler = $this->createTicketType($event, [
            'nama_tiket' => 'Reguler', 'kuota' => 5, 'sisa_kuota' => 5,
            'jam_masuk_mulai' => '10:00', 'jam_masuk_selesai' => '12:00',
        ], [$day1->id]);
        $this->createTicketType($event, ['nama_tiket' => 'VIP', 'kuota' => 5, 'sisa_kuota' => 5], [$day1->id]);

        $kode = $this->postJson('/api/orders', [
            'event_id' => $event->id,
            'nama' => 'Budi',
            'email' => 'budi@mail.com',
            'whatsapp' => '08123456789',
            'items' => [
                ['ticket_type_id' => $baby->id, 'jumlah' => 2],
                ['ticket_type_id' => $reguler->id, 'jumlah' => 2],
            ],
        ])->json('data.kode_order');

        $this->getJson("/api/payments/{$kode}/fake")->assertOk();

        $babyPass = Order::where('kode_order', $kode)->with('tickets.passes')->firstOrFail()
            ->tickets->firstWhere('ticket_type_id', $baby->id)->passes->first();

        Sanctum::actingAs($user);
        $this->travelTo(Carbon::parse('2026-11-15 09:00:00'));

        // Satu tiket Baby Shower sudah masuk pada gelombangnya.
        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id, 'kode_qr' => $babyPass->kode_qr,
        ])->assertOk()->assertJsonPath('status', 'valid');

        $respon = $this->getJson("/api/partner/scan/sessions/{$event->id}")->assertOk();

        $this->assertTrue($respon->json('ada_jadwal_sesi'));
        $this->assertSame($day1->id, $respon->json('sesi_aktif_id'));

        $sesi = collect($respon->json('data'))->keyBy('label');
        $this->assertSame('berjalan', $sesi['Day 1']['status_waktu']);
        $this->assertSame('akan_datang', $sesi['Day 2']['status_waktu']);

        $kategori = collect($respon->json('kategori'))->keyBy('nama_tiket');
        $this->assertSame('dibuka', $kategori['Baby Shower']['status']);
        $this->assertSame(2, $kategori['Baby Shower']['total_pass']);
        $this->assertSame(1, $kategori['Baby Shower']['total_hadir']);
        $this->assertSame('belum_dibuka', $kategori['Reguler']['status']);
        $this->assertSame(60, $kategori['Reguler']['menit_ke_buka']);
        $this->assertSame('tanpa_jadwal', $kategori['VIP']['status']);

        // Gelombang berikutnya otomatis berubah status begitu jamnya tiba.
        $this->travelTo(Carbon::parse('2026-11-15 10:30:00'));

        $kategori = collect(
            $this->getJson("/api/partner/scan/sessions/{$event->id}")->json('kategori')
        )->keyBy('nama_tiket');

        $this->assertSame('sudah_ditutup', $kategori['Baby Shower']['status']);
        $this->assertSame('dibuka', $kategori['Reguler']['status']);

        // Di luar hari sesi, panel tidak boleh menampilkan baris kategori sama
        // sekali: gerbangnya memang belum pernah dibuka hari itu, dan daftar
        // panjang "belum dibuka" cuma bising buat petugas.
        $this->travelTo(Carbon::parse('2026-10-14 14:00:00'));

        $kategori = collect(
            $this->getJson("/api/partner/scan/sessions/{$event->id}")->json('kategori')
        );

        $this->assertSame([], $kategori->all());
    }

    /**
     * Buka lebih awal (satu config global): gerbang menerima 30 menit sebelum
     * jam masuk kategori, jam tutup tidak bergeser, dan pesan penolakan
     * menyebut jam yang benar-benar ditegakkan (07:30), bukan jam resmi (08:00).
     */
    public function test_scan_opens_early_from_global_config(): void
    {
        config(['nontix.buka_lebih_awal_menit' => 30]);

        Queue::fake();
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);

        $day1 = $event->sessions()->create(['label' => 'Day 1', 'nama_session' => 'Pembuka', 'urutan' => 1, 'kapasitas' => 100]);
        $baby = $this->createTicketType($event, [
            'nama_tiket' => 'Baby Shower',
            'kuota' => 5,
            'sisa_kuota' => 5,
            'jam_masuk_mulai' => '08:00',
            'jam_masuk_selesai' => '10:00',
        ], [$day1->id]);

        $kode = $this->postJson('/api/orders', [
            'event_id' => $event->id,
            'nama' => 'Budi',
            'email' => 'budi@mail.com',
            'whatsapp' => '08123456789',
            'items' => [['ticket_type_id' => $baby->id, 'jumlah' => 3]],
        ])->json('data.kode_order');

        $this->getJson("/api/payments/{$kode}/fake")->assertOk();

        $passes = Order::where('kode_order', $kode)->with('tickets.passes')->firstOrFail()
            ->tickets->flatMap->passes->values();

        Sanctum::actingAs($user);

        // 07:29 — satu menit sebelum gerbang buka: ditolak, dan pesannya
        // menyebut 07:30 supaya petugas tidak salah ngomong ke pengunjung.
        $this->travelTo(Carbon::parse('2026-11-15 07:29:00'));

        $respon = $this->postJson('/api/partner/scan', [
            'event_id' => $event->id, 'session_id' => $day1->id, 'kode_qr' => $passes[0]->kode_qr,
        ])->assertOk()->assertJsonPath('status', 'not_open');

        $this->assertStringContainsString('07:30', (string) $respon->json('message'));

        // 07:30 — gerbang buka.
        $this->travelTo(Carbon::parse('2026-11-15 07:30:00'));

        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id, 'session_id' => $day1->id, 'kode_qr' => $passes[0]->kode_qr,
        ])->assertOk()->assertJsonPath('status', 'valid');

        // 10:00 — masih lolos: hanya sisi buka yang bergeser.
        $this->travelTo(Carbon::parse('2026-11-15 10:00:00'));

        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id, 'session_id' => $day1->id, 'kode_qr' => $passes[1]->kode_qr,
        ])->assertOk()->assertJsonPath('status', 'valid');

        // 10:01 — tutup seperti biasa.
        $this->travelTo(Carbon::parse('2026-11-15 10:01:00'));

        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id, 'session_id' => $day1->id, 'kode_qr' => $passes[2]->kode_qr,
        ])->assertOk()->assertJsonPath('status', 'closed');
    }

    /**
     * Petugas & gate ikut tercatat di riwayat check-in.
     *
     * Sebelumnya layar scan tidak mengirim staff_id/gate_id sama sekali, jadi
     * kolom Petugas dan Gate di laporan selalu kosong. Sekalian mengunci bug
     * tabel: nama tabelnya `staff` (tunggal), bukan `staffs`.
     */
    public function test_scan_mencatat_petugas_dan_gate(): void
    {
        Queue::fake();
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);

        $gate = Gate::create(['organizer_id' => $organizer->id, 'nama_gate' => 'Gate Utama']);
        $petugas = Staff::create([
            'organizer_id' => $organizer->id,
            'gate_id' => $gate->id,
            'nama' => 'Siti',
            'peran' => 'Scanner',
        ]);

        $baby = $this->createTicketType($event, [
            'nama_tiket' => 'Baby Shower',
            'kuota' => 5,
            'sisa_kuota' => 5,
        ]);

        $kode = $this->postJson('/api/orders', [
            'event_id' => $event->id,
            'nama' => 'Budi',
            'email' => 'budi@mail.com',
            'whatsapp' => '08123456789',
            'items' => [['ticket_type_id' => $baby->id, 'jumlah' => 1]],
        ])->json('data.kode_order');

        $this->getJson("/api/payments/{$kode}/fake")->assertOk();

        $pass = Order::where('kode_order', $kode)->with('tickets.passes')->firstOrFail()
            ->tickets->flatMap->passes->values()->first();

        Sanctum::actingAs($user);

        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id,
            'kode_qr' => $pass->kode_qr,
            'staff_id' => $petugas->id,
            'gate_id' => $gate->id,
        ])->assertOk()->assertJsonPath('status', 'valid');

        $checkin = Checkin::where('kode_qr', $pass->kode_qr)
            ->where('status', 'berhasil')
            ->firstOrFail();

        $this->assertSame($petugas->id, $checkin->staff_id);
        $this->assertSame($gate->id, $checkin->gate_id);

        // Riwayat kehadiran membawa nama petugasnya, bukan hanya id.
        $riwayat = $this->getJson("/api/partner/attendance?event_id={$event->id}")
            ->assertOk()
            ->json('checkins.0');

        $this->assertSame('Siti', $riwayat['staff']['nama']);
        $this->assertSame('Gate Utama', $riwayat['gate']['nama_gate']);
    }

    public function test_login_staff_selalu_dicatat_dengan_identitas_dan_gate_akunnya(): void
    {
        Queue::fake();
        [$partner, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);
        $gate = Gate::create(['organizer_id' => $organizer->id, 'nama_gate' => 'Gate Staff']);
        $staffUser = User::create([
            'nama' => 'Rina', 'email' => 'rina.staff@mail.com', 'password' => 'sementara123',
            'peran' => Role::STAFF, 'organizer_id' => $organizer->id, 'status' => 'aktif',
        ]);
        $staff = Staff::create([
            'organizer_id' => $organizer->id, 'user_id' => $staffUser->id,
            'gate_id' => $gate->id, 'nama' => 'Rina', 'email' => $staffUser->email,
        ]);
        $staffLain = Staff::create([
            'organizer_id' => $organizer->id, 'nama' => 'Petugas Lain',
        ]);
        $sesi = $event->sessions()->create(['label' => 'A', 'nama_session' => 'Sesi A', 'urutan' => 1]);
        $lain = $event->sessions()->create(['label' => 'B', 'nama_session' => 'Sesi B', 'urutan' => 2]);
        $ticketType = $this->createTicketType($event, ['harga' => 0], [$sesi->id]);
        $code = $this->postJson('/api/orders', [
            'event_id' => $event->id, 'nama' => 'Tamu', 'email' => 'tamu@mail.com', 'whatsapp' => '08123456789',
            'items' => [['ticket_type_id' => $ticketType->id, 'jumlah' => 1]],
        ])->assertCreated()->json('data.kode_order');
        $this->getJson("/api/payments/{$code}/fake")->assertOk();
        $pass = Order::where('kode_order', $code)->firstOrFail()->tickets->first()->passes->first();

        $this->assertFalse(config('nontix.enforce_staff_sessions', false));
        Sanctum::actingAs($staffUser);
        $this->postJson('/api/staff/scan', [
            'event_id' => $event->id, 'kode_qr' => $pass->kode_qr,
        ])->assertOk()->assertJsonPath('status', 'valid');
        config(['nontix.enforce_staff_sessions' => true]);

        // Gunakan QR terbit lain agar percobaan aturan aktif belum pernah check-in.
        $pass->replicate()->forceFill(['kode_qr' => 'QR-TEST-STAFF-SESSION', 'status_kehadiran' => 'belum_hadir'])->save();
        $pass = $pass->newQuery()->where('kode_qr', 'QR-TEST-STAFF-SESSION')->firstOrFail();
        Sanctum::actingAs($partner);
        $this->putJson('/api/partner/staffs/'.$staff->id, ['session_ids' => [$lain->id], 'peran' => 'Koordinator'])
            ->assertOk()->assertJsonPath('data.sessions.0.id', $lain->id);
        Sanctum::actingAs($staffUser);
        $this->getJson('/api/staff/profile')->assertOk()
            ->assertJsonPath('data.peran', 'Koordinator')->assertJsonPath('data.sessions.0.id', $lain->id);
        $this->postJson('/api/staff/scan', [
            'event_id' => $event->id, 'session_id' => $lain->id, 'kode_qr' => $pass->kode_qr,
        ])->assertOk()->assertJsonPath('status', 'wrong_session');
        $this->assertDatabaseMissing('checkins', ['kode_qr' => $pass->kode_qr, 'status' => 'berhasil']);
        Sanctum::actingAs($partner);
        $this->putJson('/api/partner/staffs/'.$staff->id, ['session_ids' => []])->assertOk();
        Sanctum::actingAs($staffUser);
        $this->getJson('/api/staff/profile')->assertOk()->assertJsonPath('data.sessions', []);
        $this->postJson('/api/staff/scan', [
            'event_id' => $event->id, 'session_id' => $sesi->id, 'kode_qr' => $pass->kode_qr,
        ])->assertOk()->assertJsonPath('status', 'wrong_session');
        $this->assertDatabaseMissing('checkins', ['kode_qr' => $pass->kode_qr, 'status' => 'berhasil']);
        Sanctum::actingAs($partner);
        $this->putJson('/api/partner/staffs/'.$staff->id, ['session_ids' => [$sesi->id, $lain->id]])->assertOk();
        Sanctum::actingAs($staffUser);
        $this->postJson('/api/staff/scan', [
            'event_id' => $event->id, 'kode_qr' => $pass->kode_qr,
            // Client tidak boleh memalsukan identitas staff atau gate.
            'staff_id' => $staffLain->id, 'session_id' => $lain->id,
        ])->assertOk()->assertJsonPath('status', 'valid');

        $checkin = Checkin::where('kode_qr', $pass->kode_qr)->where('status', 'berhasil')->firstOrFail();
        $this->assertSame($staff->id, $checkin->staff_id);
        $this->assertSame($gate->id, $checkin->gate_id);

        $pass->replicate()->forceFill([
            'kode_qr' => 'QR-TEST-TANPA-SESI', 'event_session_id' => null, 'status_kehadiran' => 'belum_hadir',
        ])->save();
        $payload = ['event_id' => $event->id, 'session_id' => $sesi->id, 'kode_qr' => 'QR-TEST-TANPA-SESI'];
        $this->postJson('/api/staff/scan', $payload)->assertOk()->assertJsonPath('status', 'wrong_session');
        Sanctum::actingAs($partner);
        $this->postJson('/api/partner/scan', $payload)->assertOk()->assertJsonPath('status', 'valid');
    }

    public function test_staff_nonaktif_ditolak_dari_portal_dan_scan_meski_token_lama(): void
    {
        Queue::fake();
        [, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);
        $gate = Gate::create(['organizer_id' => $organizer->id, 'event_id' => $event->id, 'nama_gate' => 'Gate Staff']);
        $staffUser = User::create([
            'nama' => 'Rina', 'email' => 'rina.inactive@example.test', 'password' => 'sementara123',
            'peran' => Role::STAFF, 'organizer_id' => $organizer->id, 'status' => UserStatus::ACTIVE,
        ]);
        Staff::create([
            'organizer_id' => $organizer->id, 'user_id' => $staffUser->id,
            'gate_id' => $gate->id, 'nama' => 'Rina', 'email' => $staffUser->email,
        ]);
        $ticketType = $this->createTicketType($event, ['harga' => 0]);
        $code = $this->postJson('/api/orders', [
            'event_id' => $event->id, 'nama' => 'Tamu', 'email' => 'tamu.inactive@example.test', 'whatsapp' => '08123456789',
            'items' => [['ticket_type_id' => $ticketType->id, 'jumlah' => 1]],
        ])->assertCreated()->json('data.kode_order');
        $this->getJson("/api/payments/{$code}/fake")->assertOk();
        $pass = Order::where('kode_order', $code)->firstOrFail()->tickets->first()->passes->first();
        $token = $staffUser->createToken('staff-session')->plainTextToken;

        User::whereKey($staffUser->id)->update(['status' => UserStatus::INACTIVE]);

        $this->withToken($token)->getJson('/api/staff/events')->assertForbidden();
        $this->withToken($token)->postJson('/api/staff/scan', [
            'event_id' => $event->id,
            'kode_qr' => $pass->kode_qr,
        ])->assertForbidden();
        $this->assertDatabaseMissing('checkins', ['ticket_pass_id' => $pass->id]);
    }

    public function test_petugas_milik_organizer_lain_ditolak(): void
    {
        Queue::fake();
        [$user, $organizer] = $this->createPartner();
        [, $organizerLain] = $this->createPartner();
        $event = $this->createEvent($organizer);

        $petugasLain = Staff::create([
            'organizer_id' => $organizerLain->id,
            'nama' => 'Bukan Milikmu',
        ]);

        $baby = $this->createTicketType($event, [
            'nama_tiket' => 'Baby Shower',
            'kuota' => 5,
            'sisa_kuota' => 5,
        ]);

        $kode = $this->postJson('/api/orders', [
            'event_id' => $event->id,
            'nama' => 'Budi',
            'email' => 'budi@mail.com',
            'whatsapp' => '08123456789',
            'items' => [['ticket_type_id' => $baby->id, 'jumlah' => 1]],
        ])->json('data.kode_order');

        $this->getJson("/api/payments/{$kode}/fake")->assertOk();

        $pass = Order::where('kode_order', $kode)->with('tickets.passes')->firstOrFail()
            ->tickets->flatMap->passes->values()->first();

        Sanctum::actingAs($user);

        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id,
            'kode_qr' => $pass->kode_qr,
            'staff_id' => $petugasLain->id,
        ])->assertStatus(422)->assertJsonValidationErrors('staff_id');

        // Tiket tidak boleh ikut terpakai oleh percobaan yang ditolak.
        $this->assertSame(0, Checkin::where('kode_qr', $pass->kode_qr)->count());
    }
}
