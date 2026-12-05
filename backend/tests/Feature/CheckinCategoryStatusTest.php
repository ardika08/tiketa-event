<?php

namespace Tests\Feature;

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
        $this->assertSame('belum_dibuka', $kategori[$visitorDay2->id]['status']);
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
}
