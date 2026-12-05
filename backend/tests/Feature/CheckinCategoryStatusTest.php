<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithNontix;
use Tests\TestCase;

/**
 * Panel gelombang di halaman scan menampilkan SEMUA jenis tiket event, tetapi
 * dulu status jam setiap tiket dihitung memakai tanggal SESI AKTIF. Akibatnya
 * tiket hari ke-2 ikut terbaca "SEDANG DIBUKA" saat hari ke-1 baru mulai —
 * pintu gerbang hari esok tampak terbuka hari ini.
 *
 * Test ini mengunci: status tiap kategori harus memakai sesi milik tiket itu
 * sendiri, bukan sesi yang kebetulan sedang aktif di layar.
 */
class CheckinCategoryStatusTest extends TestCase
{
    use InteractsWithNontix, RefreshDatabase;

    public function test_angka_hadir_kategori_tidak_hilang_di_sesi_lain_yang_tanggalnya_sama(): void
    {
        // Bug nyata: Day 1 punya "Experience A" dan "Expo B" dengan tanggal
        // identik. Tiket babycrawling terdaftar di Expo B; QR-nya ter-scan dan
        // tercatat hadir. Tapi panel menghitung angka hadir hanya dari SESI
        // AKTIF (= Experience A) — pass babycrawling tersimpan di sesi Expo B,
        // jadi barisnya tetap 0/0 padahal tiket lain di sesi aktif sudah
        // menunjukkan kehadirannya.
        config(['nontix.buka_lebih_awal_menit' => 0]);
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);

        $experience = $event->sessions()->create([
            'nama_session' => 'Experience A', 'label' => 'Day 1 Experience A', 'urutan' => 1,
            'tanggal_mulai' => '2026-12-05 08:00:00', 'tanggal_selesai' => '2026-12-05 20:00:00',
        ]);
        $expo = $event->sessions()->create([
            'nama_session' => 'Expo B', 'label' => 'Day 1 Expo B', 'urutan' => 2,
            'tanggal_mulai' => '2026-12-05 08:00:00', 'tanggal_selesai' => '2026-12-05 20:00:00',
        ]);

        $visitor = $this->createTicketType($event, [
            'nama_tiket' => 'Visitor Day 1', 'jam_masuk_mulai' => '07:30', 'jam_masuk_selesai' => '20:00',
        ], [$experience->id]);
        $crawling = $this->createTicketType($event, [
            'nama_tiket' => 'Babycrawling Competition', 'jam_masuk_mulai' => '09:00', 'jam_masuk_selesai' => '10:30',
        ], [$expo->id]);

        $kode = $this->postJson('/api/orders', [
            'event_id' => $event->id, 'nama' => 'Sari', 'email' => 'sari@mail.com', 'whatsapp' => '08123456789',
            'items' => [
                ['ticket_type_id' => $visitor->id, 'jumlah' => 2],
                ['ticket_type_id' => $crawling->id, 'jumlah' => 3],
            ],
        ])->assertCreated()->json('data.kode_order');
        $this->getJson("/api/payments/{$kode}/fake")->assertOk();

        $tickets = Order::where('kode_order', $kode)->with('tickets.passes')->firstOrFail()->tickets;
        $passCrawling = $tickets->firstWhere('ticket_type_id', $crawling->id)->passes->first();

        // Check-in QR babycrawling (sesi Expo B) pada jam sesi itu terbuka.
        Sanctum::actingAs($user);
        $this->travelTo(Carbon::parse('2026-12-05 09:05:00', 'Asia/Jakarta'));
        $this->postJson('/api/partner/scan', [
            'event_id' => $event->id,
            'kode_qr' => $passCrawling->kode_qr,
            'session_id' => $expo->id,
            'gate' => 'Gate 1',
        ])->assertOk();

        // Panel harus menunjukkan kehadiran babycrawling WALAU sesi aktif
        // layar adalah Experience A (tanggalnya sama, diurut lebih dulu).
        $this->travelTo(Carbon::parse('2026-12-05 09:10:00', 'Asia/Jakarta'));
        $kategori = collect(
            $this->getJson("/api/partner/scan/sessions/{$event->id}")
                ->assertOk()
                ->json('kategori')
        )->keyBy('id');

        $this->assertSame(3, $kategori[$crawling->id]['total_pass']);
        $this->assertSame(1, $kategori[$crawling->id]['total_hadir']);
    }

    public function test_panel_beralih_ke_day_2_tanpa_membuka_scanner_sebelum_jadwal(): void
    {
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);
        $event->sessions()->create([
            'nama_session' => 'Day 1', 'label' => 'Day 1', 'urutan' => 1,
            'tanggal_mulai' => '2026-12-05 08:00:00', 'tanggal_selesai' => '2026-12-05 20:00:00',
        ]);
        $day2 = $event->sessions()->create([
            'nama_session' => 'Day 2', 'label' => 'Day 2', 'urutan' => 2,
            'tanggal_mulai' => '2026-12-06 08:00:00', 'tanggal_selesai' => '2026-12-06 20:00:00',
        ]);
        $this->createTicketType($event, [
            'jam_masuk_mulai' => '07:30', 'jam_masuk_selesai' => '20:00',
        ], [$day2->id]);

        Sanctum::actingAs($user);
        foreach (['06:00:00' => 'akan_datang', '21:00:00' => 'sudah_lewat'] as $jam => $status) {
            $this->travelTo(Carbon::parse("2026-12-06 {$jam}", 'Asia/Jakarta'));
            $this->getJson("/api/partner/scan/sessions/{$event->id}")
                ->assertOk()
                ->assertJsonPath('sesi_aktif_id', $day2->id)
                ->assertJsonPath('data.1.status_waktu', $status)
                ->assertJsonPath('scan_tersedia', false);
        }
    }

    public function test_kategori_hari_kedua_tidak_terbaca_dibuka_hari_pertama(): void
    {
        config(['nontix.buka_lebih_awal_menit' => 0]);
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);

        $day1 = $event->sessions()->create([
            'nama_session' => 'Day 1', 'label' => 'Day 1', 'urutan' => 1,
            'tanggal_mulai' => '2026-12-05 08:00:00', 'tanggal_selesai' => '2026-12-05 20:00:00',
        ]);
        $day2 = $event->sessions()->create([
            'nama_session' => 'Day 2', 'label' => 'Day 2', 'urutan' => 2,
            'tanggal_mulai' => '2026-12-06 08:00:00', 'tanggal_selesai' => '2026-12-06 20:00:00',
        ]);

        $visitorDay1 = $this->createTicketType($event, [
            'nama_tiket' => 'Visitor Day 1', 'jam_masuk_mulai' => '07:30', 'jam_masuk_selesai' => '20:00',
        ], [$day1->id]);
        $visitorDay2 = $this->createTicketType($event, [
            'nama_tiket' => 'Visitor Day 2', 'jam_masuk_mulai' => '07:30', 'jam_masuk_selesai' => '20:00',
        ], [$day2->id]);

        Sanctum::actingAs($user);
        $this->travelTo(Carbon::parse('2026-12-05 08:05:00', 'Asia/Jakarta'));

        $kategori = collect(
            $this->getJson("/api/partner/scan/sessions/{$event->id}")
                ->assertOk()
                ->json('kategori')
        )->keyBy('id');

        $this->assertSame('dibuka', $kategori[$visitorDay1->id]['status']);

        // Inti bug: tiket hari esok tidak boleh terbaca "dibuka" hari ini.
        // Sejak panel menyaring kategori, tiket hari lain tidak dikirim sama
        // sekali — lebih aman daripada mengirim baris berstatus "belum_dibuka"
        // yang dulu bisa salah terbaca petugas sebagai gerbang hari ini.
        $this->assertArrayNotHasKey($visitorDay2->id, $kategori->all());
    }

    public function test_jam_kategori_hari_kedua_tetap_dinilai_dengan_jam_nya_sendiri_saat_harinya_tiba(): void
    {
        config(['nontix.buka_lebih_awal_menit' => 0]);
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);

        $day1 = $event->sessions()->create([
            'nama_session' => 'Day 1', 'label' => 'Day 1', 'urutan' => 1,
            'tanggal_mulai' => '2026-12-05 08:00:00', 'tanggal_selesai' => '2026-12-05 20:00:00',
        ]);
        $day2 = $event->sessions()->create([
            'nama_session' => 'Day 2', 'label' => 'Day 2', 'urutan' => 2,
            'tanggal_mulai' => '2026-12-06 08:00:00', 'tanggal_selesai' => '2026-12-06 20:00:00',
        ]);
        $this->createTicketType($event, [
            'nama_tiket' => 'Visitor Day 2', 'jam_masuk_mulai' => '13:00', 'jam_masuk_selesai' => '16:00',
        ], [$day2->id]);

        Sanctum::actingAs($user);

        // Hari ke-2 pukul 12:00 — jendela tiket belum dibuka walau sesi berjalan.
        $this->travelTo(Carbon::parse('2026-12-06 12:00:00', 'Asia/Jakarta'));
        $status = collect($this->getJson("/api/partner/scan/sessions/{$event->id}")->json('kategori'))
            ->firstWhere('nama_tiket', 'Visitor Day 2')['status'];
        $this->assertSame('belum_dibuka', $status);

        // Hari ke-2 pukul 14:00 — jendela tiket dibuka.
        $this->travelTo(Carbon::parse('2026-12-06 14:00:00', 'Asia/Jakarta'));
        $status = collect($this->getJson("/api/partner/scan/sessions/{$event->id}")->json('kategori'))
            ->firstWhere('nama_tiket', 'Visitor Day 2')['status'];
        $this->assertSame('dibuka', $status);
    }

    public function test_panel_hanya_menampilkan_tiket_hari_ini_kecuali_ada_jadwal_manual(): void
    {
        // Permintaan operasional: petugas di gerbang hanya butuh kategori yang
        // relevan hari ini. Tiket hari lain disembunyikan supaya tidak ada
        // "SEDANG DIBUKA" palsu di daftar, TAPI jadwal yang sudah diubah admin
        // secara manual tetap tampil — admin menandainya dengan sengaja.
        config(['nontix.buka_lebih_awal_menit' => 0]);
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);

        $day1 = $event->sessions()->create([
            'nama_session' => 'Day 1', 'label' => 'Day 1', 'urutan' => 1,
            'tanggal_mulai' => '2026-12-05 08:00:00', 'tanggal_selesai' => '2026-12-05 20:00:00',
        ]);
        $day2 = $event->sessions()->create([
            'nama_session' => 'Day 2', 'label' => 'Day 2', 'urutan' => 2,
            'tanggal_mulai' => '2026-12-06 08:00:00', 'tanggal_selesai' => '2026-12-06 20:00:00',
        ]);

        $this->createTicketType($event, [
            'nama_tiket' => 'Visitor Day 1', 'jam_masuk_mulai' => '07:30', 'jam_masuk_selesai' => '20:00',
        ], [$day1->id]);
        $besok = $this->createTicketType($event, [
            'nama_tiket' => 'Visitor Day 2', 'jam_masuk_mulai' => '07:30', 'jam_masuk_selesai' => '20:00',
        ], [$day2->id]);
        $manual = $this->createTicketType($event, [
            'nama_tiket' => 'Workshop Besok Manual', 'jam_masuk_mulai' => '09:00', 'jam_masuk_selesai' => '11:00',
        ], [$day2->id]);

        Sanctum::actingAs($user);
        $this->travelTo(Carbon::parse('2026-12-05 08:05:00', 'Asia/Jakarta'));

        $nama = collect($this->getJson("/api/partner/scan/sessions/{$event->id}")->assertOk()->json('kategori'))
            ->pluck('nama_tiket')->all();

        $this->assertContains('Visitor Day 1', $nama);
        $this->assertNotContains('Visitor Day 2', $nama, 'Tiket hari lain harus disembunyikan.');

        // Admin mengubah jadwal tiket hari esok secara manual -> boleh muncul.
        $this->putJson("/api/partner/scan/sessions/{$event->id}/jadwal", [
            'session_id' => $day2->id,
            'ticket_type_id' => $manual->id,
            'checkin_mulai' => '2026-12-06T09:00',
            'checkin_selesai' => '2026-12-06T11:00',
        ])->assertOk();

        $nama = collect($this->getJson("/api/partner/scan/sessions/{$event->id}")->assertOk()->json('kategori'))
            ->pluck('nama_tiket')->all();

        $this->assertContains('Workshop Besok Manual', $nama, 'Jadwal manual admin tetap ditampilkan.');
        $this->assertNotContains('Visitor Day 2', $nama);

        // Jangan bocorkan id tiket hari lain yang tidak ditampilkan.
        $this->assertNotContains($besok->id, collect($this->getJson("/api/partner/scan/sessions/{$event->id}")
            ->json('kategori'))->pluck('id')->all());
    }

    public function test_kategori_diurutkan_dari_yang_paling_dekat_buka(): void
    {
        // Panel dulu mengurutkan hanya berdasarkan jam_masuk_mulai, sehingga
        // kategori yang sudah tutup bisa nangkring di atas kategori yang bentar
        // lagi buka. Sekarang: yang sedang dibuka paling atas, lalu yang paling
        // dekat waktu buka, lalu sisanya.
        config(['nontix.buka_lebih_awal_menit' => 0]);
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);

        $day1 = $event->sessions()->create([
            'nama_session' => 'Day 1', 'label' => 'Day 1', 'urutan' => 1,
            'tanggal_mulai' => '2026-12-05 08:00:00', 'tanggal_selesai' => '2026-12-05 20:00:00',
        ]);

        $this->createTicketType($event, [
            'nama_tiket' => 'Sudah Tutup', 'jam_masuk_mulai' => '06:00', 'jam_masuk_selesai' => '07:00',
        ], [$day1->id]);
        $this->createTicketType($event, [
            'nama_tiket' => 'Buka Nanti 10', 'jam_masuk_mulai' => '10:00', 'jam_masuk_selesai' => '12:00',
        ], [$day1->id]);
        $this->createTicketType($event, [
            'nama_tiket' => 'Buka Nanti 09', 'jam_masuk_mulai' => '09:00', 'jam_masuk_selesai' => '11:00',
        ], [$day1->id]);
        $this->createTicketType($event, [
            'nama_tiket' => 'Sedang Dibuka', 'jam_masuk_mulai' => '07:30', 'jam_masuk_selesai' => '20:00',
        ], [$day1->id]);

        Sanctum::actingAs($user);
        $this->travelTo(Carbon::parse('2026-12-05 08:00:00', 'Asia/Jakarta'));

        $nama = collect($this->getJson("/api/partner/scan/sessions/{$event->id}")->assertOk()->json('kategori'))
            ->pluck('nama_tiket')->all();

        $this->assertSame(
            ['Sedang Dibuka', 'Buka Nanti 09', 'Buka Nanti 10', 'Sudah Tutup'],
            $nama,
        );
    }

    public function test_urutan_day_2_mencampur_jadwal_bawaan_dan_manual_sebelum_sesi_mulai(): void
    {
        config(['nontix.buka_lebih_awal_menit' => 30]);
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);
        $day2 = $event->sessions()->create([
            'nama_session' => 'Day 2', 'label' => 'Day 2', 'urutan' => 1,
            'tanggal_mulai' => '2026-12-06 08:00:00', 'tanggal_selesai' => '2026-12-06 20:00:00',
        ]);
        $visitor = $this->createTicketType($event, [
            'nama_tiket' => 'Visitor Day 2', 'jam_masuk_mulai' => '07:30', 'jam_masuk_selesai' => '20:00',
        ], [$day2->id]);
        $birthclub = $this->createTicketType($event, [
            'nama_tiket' => 'Birthclub', 'jam_masuk_mulai' => '08:00', 'jam_masuk_selesai' => '12:00',
        ], [$day2->id]);
        $creators = $this->createTicketType($event, [
            'nama_tiket' => 'Creators Gathering', 'jam_masuk_mulai' => '06:30', 'jam_masuk_selesai' => '16:00',
        ], [$day2->id]);

        Sanctum::actingAs($user);
        $this->putJson("/api/partner/scan/sessions/{$event->id}/jadwal", [
            'session_id' => $day2->id, 'ticket_type_id' => $creators->id,
            'checkin_mulai' => '2026-12-06T12:00', 'checkin_selesai' => '2026-12-06T16:00',
        ])->assertOk();

        foreach (['06:05', '07:10'] as $jam) {
            $this->travelTo(Carbon::parse("2026-12-06 {$jam}", 'Asia/Jakarta'));
            $response = $this->getJson("/api/partner/scan/sessions/{$event->id}")->assertOk()
                ->assertJsonPath('scan_tersedia', false);
            $rows = collect($response->json('kategori'));
            $this->assertSame([$visitor->id, $birthclub->id, $creators->id], $rows->pluck('id')->all());
            $this->assertSame('07:00–20:00', $rows[0]['label_gerbang']);
            $this->assertSame('belum_dibuka', $rows[0]['status']);
        }
    }

    public function test_jadwal_manual_terbaca_walau_tiket_ada_di_sesi_lain_yang_jam_nya_sama(): void
    {
        // Kasus nyata: Day 1 punya dua sesi (Experience A & Expo B) dengan
        // tanggal identik 08:00–20:00. Jadwal manual disimpan untuk tiket di
        // Expo B, tetapi sesi yang terbaca "berjalan" adalah Experience A
        // (sesi pertama). Pivot manual milik Expo B tidak pernah dibaca, jadi
        // panel tetap menampilkan jam bawaan 07:30–09:30 dan "SEDANG DIBUKA"
        // meski admin sudah mengubahnya jadi 08:00–08:30.
        config(['nontix.buka_lebih_awal_menit' => 30]);
        [$user, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);

        $expA = $event->sessions()->create([
            'nama_session' => 'Expo A', 'label' => 'Day 1 Experience A', 'urutan' => 1,
            'tanggal_mulai' => '2026-12-05 08:00:00', 'tanggal_selesai' => '2026-12-05 20:00:00',
        ]);
        $expB = $event->sessions()->create([
            'nama_session' => 'Expo B', 'label' => 'Day 1 Expo B', 'urutan' => 2,
            'tanggal_mulai' => '2026-12-05 08:00:00', 'tanggal_selesai' => '2026-12-05 20:00:00',
        ]);
        $this->createTicketType($event, ['nama_tiket' => 'Tiket A'], [$expA->id]);
        $yoga = $this->createTicketType($event, [
            'nama_tiket' => 'Single Prenatal Yoga', 'jam_masuk_mulai' => '07:30', 'jam_masuk_selesai' => '09:30',
        ], [$expB->id]);

        Sanctum::actingAs($user);

        $this->putJson("/api/partner/scan/sessions/{$event->id}/jadwal", [
            'session_id' => $expB->id,
            'ticket_type_id' => $yoga->id,
            'checkin_mulai' => '2026-12-05T08:00',
            'checkin_selesai' => '2026-12-05T08:30',
        ])->assertOk();

        // 08:35 — jendela manual 08:00–08:30 sudah lewat.
        $this->travelTo(Carbon::parse('2026-12-05 08:35:00', 'Asia/Jakarta'));

        $row = collect($this->getJson("/api/partner/scan/sessions/{$event->id}")->assertOk()->json('kategori'))
            ->firstWhere('id', $yoga->id);

        $this->assertSame('sudah_ditutup', $row['status']);
        $this->assertSame('08:00–08:30', $row['label_gerbang']);
    }
}
