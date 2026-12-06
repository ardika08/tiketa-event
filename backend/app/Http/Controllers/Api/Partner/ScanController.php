<?php

namespace App\Http\Controllers\Api\Partner;

use App\Models\Checkin;
use App\Models\Event;
use App\Models\EventSession;
use App\Models\Gate;
use App\Models\Staff;
use App\Models\TicketType;
use App\Services\CheckinService;
use App\Support\JadwalMasuk;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ScanController extends PartnerController
{
    /**
     * Data halaman Scan: daftar sesi + jadwal gelombang kategori tiket.
     *
     * Digabung dalam satu endpoint supaya halaman scan cukup sekali muat, dan
     * supaya aturan waktu yang dipakai backend (App\Support\JadwalMasuk) sama
     * persis dengan yang ditampilkan ke petugas — panel jadwal dan penolakan di
     * gerbang tidak mungkin berbeda.
     *
     * Sesi dipilih otomatis dari jendela manual yang terbuka atau sesi yang
     * menerima check-in bawaan. Tanggal acara tetap tidak berubah.
     */
    public function sessions(Request $request, Event $event)
    {
        $this->authorizeEvent($request, $event);
        if ($request->user()->isStaff()) {
            $this->requireLinkedStaff($request, $event);
        }

        $sekarang = now();

        $sessions = $event->sessions()
            ->with(['ticketTypes' => fn ($q) => $q->where('ticket_types.event_id', $event->id)->orderBy('nama_tiket')])
            ->withCount([
                'ticketPasses as total_pass',
                'ticketPasses as total_hadir' => fn ($q) => $q->where('status_kehadiran', 'hadir'),
            ])
            ->get();

        $sesiBerjalan = $sessions->first(
            fn (EventSession $s) => JadwalMasuk::statusSesi($s->tanggal_mulai, $s->tanggal_selesai, $sekarang) === 'berjalan'
        );
        $sesiBawaan = $sesiBerjalan ?? $sessions->first();

        $jadwal = collect();
        $tersedia = [];
        $manualTerbuka = [];
        $adaJadwalManual = false;
        foreach ($sessions as $session) {
            $statusSesi = JadwalMasuk::statusTanggal($session->tanggal_mulai, $session->tanggal_selesai, $sekarang);
            $tersedia[$session->id] = false;

            foreach ($session->ticketTypes as $ticketType) {
                $mulai = $ticketType->pivot->checkin_mulai;
                $selesai = $ticketType->pivot->checkin_selesai;
                $manual = JadwalMasuk::statusCheckinManual($mulai, $selesai, $sekarang);
                $jadwal->push([
                    'session_id' => $session->id,
                    'ticket_type_id' => $ticketType->id,
                    'nama_tiket' => $ticketType->nama_tiket,
                    'checkin_mulai' => JadwalMasuk::waktuCheckin($mulai)?->format(JadwalMasuk::FORMAT_CHECKIN),
                    'checkin_selesai' => JadwalMasuk::waktuCheckin($selesai)?->format(JadwalMasuk::FORMAT_CHECKIN),
                ]);

                $adaJadwalManual = $adaJadwalManual || $manual !== null;
                if ($manual === 'dalam') {
                    $manualTerbuka[$session->id] = $tersedia[$session->id] = true;
                } elseif ($manual === null && ($statusSesi === 'dalam' || ($statusSesi === null && $session->id === $sesiBawaan?->id))
                    && $this->jamKategoriTerbuka($ticketType, $sekarang)) {
                    $tersedia[$session->id] = true;
                }
            }
        }

        // Sales assignment changes do not change the session encoded in an issued QR.
        $sesiPerluCek = $sessions->filter(function (EventSession $s) use ($tersedia, $sesiBawaan, $sekarang) {
            $status = JadwalMasuk::statusTanggal($s->tanggal_mulai, $s->tanggal_selesai, $sekarang);

            return ! $tersedia[$s->id] && ($status === 'dalam' || ($status === null && $s->id === $sesiBawaan?->id));
        })->modelKeys();
        $tanpaSesiTerbuka = false;
        if ($sesiPerluCek || ($sessions->isNotEmpty() && ! in_array(true, $tersedia, true))) {
            $terbit = DB::table('ticket_passes as pass')
                ->join('tickets as tiket', 'tiket.id', '=', 'pass.ticket_id')
                ->join('orders as pesanan', 'pesanan.id', '=', 'tiket.order_id')
                ->join('ticket_types as jenis', 'jenis.id', '=', 'tiket.ticket_type_id')
                ->leftJoin('event_session_ticket_type as pasangan', function ($join) {
                    $join->on('pasangan.event_session_id', '=', 'pass.event_session_id')
                        ->on('pasangan.ticket_type_id', '=', 'tiket.ticket_type_id');
                })
                ->whereNull('pasangan.id')
                ->where(fn ($q) => $q->whereIn('pass.event_session_id', $sesiPerluCek)->orWhereNull('pass.event_session_id'))
                ->where('pesanan.event_id', $event->id)
                ->where('pesanan.status', \App\Enums\OrderStatus::PAID->value)
                ->distinct()
                ->get(['pass.event_session_id', 'jenis.jam_masuk_mulai', 'jenis.jam_masuk_selesai']);
            foreach ($terbit as $row) {
                $jam = JadwalMasuk::statusJam(JadwalMasuk::jamBukaEfektif($row->jam_masuk_mulai), $row->jam_masuk_selesai, $sekarang);
                if ($jam === null || $jam === 'dalam') {
                    if ($row->event_session_id === null) {
                        $tanpaSesiTerbuka = true;
                    } else {
                        $tersedia[$row->event_session_id] = true;
                    }
                }
            }
        }
        // Sesi yang ditampilkan boleh belum buka; izin scan tetap dari $tersedia.
        // Jangan kembali ke sesi pertama event saat menunggu jadwal hari baru.
        $sesiMendatang = $sessions->filter(fn (EventSession $s) => $s->tanggal_mulai?->gt($sekarang))
            ->sortBy('tanggal_mulai');
        $sesiLewat = $sessions->filter(fn (EventSession $s) => $s->tanggal_selesai?->lt($sekarang))
            ->sortByDesc('tanggal_selesai');
        $sesiTampilan = $sesiBerjalan
            ?? $sesiMendatang->first(fn (EventSession $s) => $s->tanggal_mulai->isSameDay($sekarang))
            ?? $sesiLewat->first(fn (EventSession $s) => $s->tanggal_selesai->isSameDay($sekarang))
            ?? $sesiMendatang->first()
            ?? $sesiLewat->first()
            ?? $sessions->first();

        $sesiAktif = $adaJadwalManual
            ? ($sessions->first(fn (EventSession $s) => isset($manualTerbuka[$s->id]))
                ?? ($sesiBerjalan && $tersedia[$sesiBerjalan->id] ? $sesiBerjalan : null)
                ?? $sessions->first(fn (EventSession $s) => $tersedia[$s->id])
                ?? $sesiTampilan)
            : $sesiTampilan;
        $kategoriAktif = $sesiAktif?->ticketTypes->keyBy('id') ?? collect();

        // Peta tiket → sesi & pivot miliknya SENDIRI.
        //
        // Panel menampilkan semua jenis tiket event, bukan hanya milik sesi
        // aktif. Kalau tanggal sesi aktif dipakai untuk semuanya, tiket hari
        // ke-2 terbaca "SEDANG DIBUKA" padahal hari ke-1 baru mulai — gerbang
        // besok tampak terbuka hari ini.
        //
        // Jadwal manual juga bisa tersimpan pada sesi mana pun tempat tiket itu
        // terdaftar. Contoh nyata: Day 1 punya "Experience A" dan "Expo B"
        // dengan tanggal identik. Admin mengubah jadwal tiket Expo B, tetapi
        // sesi yang terbaca "berjalan" adalah Experience A — pivot manualnya
        // tidak pernah dibaca, jadi panel tetap memakai jam bawaan seolah
        // perubahan tidak tersimpan. Karena itu pivot ber-jadwal manual selalu
        // menang, dan sesi pemiliknya ikut dipakai menilai tanggal.
        $sesiPerTiket = [];
        $pivotPerTiket = [];
        foreach ($sessions as $s) {
            foreach ($s->ticketTypes as $t) {
                $sesiPerTiket[$t->id] ??= $s;
                $pivotPerTiket[$t->id] ??= $t->pivot;
                if ($t->pivot?->checkin_mulai && $t->pivot?->checkin_selesai) {
                    $sesiPerTiket[$t->id] = $s;
                    $pivotPerTiket[$t->id] = $t->pivot;
                } elseif ($s->id === $sesiAktif?->id) {
                    $sesiPerTiket[$t->id] = $s;
                }
            }
        }

        // Jumlah hadir per kategori dihitung untuk sesi MILIK TIKET ITU SENDIRI,
        // bukan sesi yang kebetulan aktif di layar.
        //
        // Dulu angkanya hanya diambil dari `$sesiAktif`. Kalau satu hari punya
        // dua sesi (mis. "Day 1 Experience A" & "Day 1 Expo B"), tiket yang
        // terdaftar di sesi kedua selalu tampil 0/0 — QR-nya sudah ter-scan dan
        // tercatat hadir di sesi Expo B, tetapi panel menghitung pass di
        // Experience A saja. Petugas melihat "belum ada yang masuk" padahal
        // antrean sudah lewat.
        //
        // Agregasi dikelompokkan per (jenis tiket, sesi) lalu dijumlahkan untuk
        // sesi-sesi pada hari yang sama dengan sesi penilai status tiket itu.
        // Satu tiket = satu pass per sesi, jadi angka ini tetap "berapa tiket
        // yang sudah masuk" dan tidak mencampur hari lain.
        $hitungPerSesi = collect();

        if ($sesiAktif) {
            $hitungPerSesi = DB::table('ticket_passes')
                ->join('tickets', 'tickets.id', '=', 'ticket_passes.ticket_id')
                ->whereIn('ticket_passes.event_session_id', $sessions->modelKeys())
                ->groupBy('tickets.ticket_type_id', 'ticket_passes.event_session_id')
                ->selectRaw(
                    'tickets.ticket_type_id as ticket_type_id, ticket_passes.event_session_id as event_session_id, COUNT(*) as total_pass, SUM(CASE WHEN ticket_passes.status_kehadiran = ? THEN 1 ELSE 0 END) as total_hadir',
                    ['hadir'],
                )
                ->get()
                ->groupBy('ticket_type_id');
        }

        /** Sesi yang boleh menyumbang angka untuk sebuah jenis tiket. */
        $sesiPenghitung = function (TicketType $t) use ($sesiPerTiket, $sesiAktif, $sessions): array {
            $sesiTiket = $sesiPerTiket[$t->id] ?? null;

            if (! $sesiTiket) {
                return $sesiAktif ? [$sesiAktif->id] : [];
            }

            $tanggal = $sesiTiket->tanggal_mulai?->toDateString();

            if ($tanggal === null) {
                return [$sesiTiket->id];
            }

            $sehari = $sessions
                ->filter(fn (EventSession $s) => $s->tanggal_mulai?->toDateString() === $tanggal)
                ->filter(fn (EventSession $s) => $s->ticketTypes->contains('id', $t->id))
                ->modelKeys();

            return $sehari ?: [$sesiTiket->id];
        };

        $jenisTiket = $event->ticketTypes()
            ->orderByRaw('jam_masuk_mulai is null')
            ->orderBy('jam_masuk_mulai')
            ->orderBy('nama_tiket')
            ->get(['id', 'nama_tiket', 'jam_masuk_mulai', 'jam_masuk_selesai']);
        $adaJadwalSesi = $sessions->contains(fn (EventSession $s) => $s->tanggal_mulai !== null || $s->tanggal_selesai !== null);
        $kategori = $jenisTiket
            ->map(function (TicketType $t) use ($sekarang, $hitungPerSesi, $sesiPenghitung, $sesiAktif, $kategoriAktif, $sesiPerTiket, $pivotPerTiket) {
                // Jumlahkan angka dari sesi-sesi milik tiket ini pada hari yang
                // sama (lihat $sesiPenghitung di atas).
                $angka = collect($hitungPerSesi->get($t->id) ?? [])
                    ->filter(fn ($row) => in_array($row->event_session_id, $sesiPenghitung($t), true))
                    ->reduce(function ($carry, $row) {
                        return [
                            'total_pass' => ($carry['total_pass'] ?? 0) + (int) $row->total_pass,
                            'total_hadir' => ($carry['total_hadir'] ?? 0) + (int) $row->total_hadir,
                        ];
                    }, ['total_pass' => 0, 'total_hadir' => 0]);
                // Pivot milik tiket sendiri; fallback ke pivot sesi aktif untuk
                // tiket yang belum punya jadwal manual di sesi mana pun.
                $pivot = $pivotPerTiket[$t->id] ?? $kategoriAktif->get($t->id)?->pivot;
                $mulai = $pivot?->checkin_mulai;
                $selesai = $pivot?->checkin_selesai;
                // Sesi yang dipakai menilai jam tiket: sesi miliknya sendiri
                // kalau ada, supaya tiket hari lain tidak ikut terbuka.
                $sesiTiket = $sesiPerTiket[$t->id] ?? null;
                $statusSesi = JadwalMasuk::statusTanggal($sesiTiket?->tanggal_mulai, $sesiTiket?->tanggal_selesai, $sekarang);
                $manual = JadwalMasuk::statusCheckinManual($mulai, $selesai, $sekarang);
                $buka = JadwalMasuk::waktuCheckin($mulai);
                $menitJadwal = $manual === 'belum'
                    ? (int) ceil($sekarang->diffInSeconds($buka) / 60)
                    : JadwalMasuk::menitKeBukaKategori($t->jam_masuk_mulai, $sekarang, $sesiTiket?->tanggal_mulai ?? $sesiAktif?->tanggal_mulai);

                return [
                    'id' => $t->id,
                    'nama_tiket' => $t->nama_tiket,
                    'jam_masuk_mulai' => JadwalMasuk::jam($t->jam_masuk_mulai) ?: null,
                    'jam_masuk_selesai' => JadwalMasuk::jam($t->jam_masuk_selesai) ?: null,
                    'label_jam' => JadwalMasuk::labelJam($t->jam_masuk_mulai, $t->jam_masuk_selesai),
                    // Jendela yang benar-benar ditegakkan gerbang (sudah digeser
                    // "buka lebih awal"). Dipakai layar petugas supaya badge
                    // hijau selalu cocok dengan jam yang tertulis di baris itu.
                    'label_gerbang' => JadwalMasuk::labelJam(
                        $manual !== null ? $buka->format('H:i') : JadwalMasuk::jamBukaEfektif($t->jam_masuk_mulai),
                        $manual !== null ? JadwalMasuk::waktuCheckin($selesai)->format('H:i') : $t->jam_masuk_selesai,
                    ),
                    // Konteks hari sesi dikirim ikut: di luar hari-H semua
                    // kategori harus terbaca "belum dibuka", bukan "sudah
                    // ditutup" hanya karena jamnya sudah lewat hari ini.
                    //
                    // Tanggal yang dipakai adalah tanggal sesi MILIK TIKET ini,
                    // bukan sesi yang sedang tampil. Tanpa itu tiket hari ke-2
                    // ikut terbaca "dibuka" saat hari ke-1 baru mulai.
                    'status' => match ($manual) {
                        'belum' => 'belum_dibuka',
                        'lewat' => 'sudah_ditutup',
                        'dalam' => 'dibuka',
                        default => JadwalMasuk::statusKategori(
                            $t->jam_masuk_mulai,
                            $t->jam_masuk_selesai,
                            $sekarang,
                            $sesiTiket?->tanggal_mulai ?? $sesiAktif?->tanggal_mulai,
                            $sesiTiket?->tanggal_selesai ?? $sesiAktif?->tanggal_selesai,
                        ),
                    },
                    'menit_ke_buka' => match ($manual) {
                        'belum' => $menitJadwal,
                        null => in_array($statusSesi, ['lewat', 'belum'], true) ? null : $menitJadwal,
                        default => null,
                    },
                    // Urutkan menurut jadwal kategori meskipun sesi induk masih
                    // menahan scan dan hitung mundur tidak ditampilkan.
                    '_urutan_buka' => $menitJadwal ?? ($manual === null && $t->jam_masuk_mulai && $statusSesi === 'belum' ? 0 : PHP_INT_MAX),
                    'total_pass' => (int) $angka['total_pass'],
                    'total_hadir' => (int) $angka['total_hadir'],
                ];
            })
            ->filter(function (array $row) use ($sekarang, $sesiPerTiket, $pivotPerTiket): bool {
                // Panel gerbang hanya memuat kategori hari ini; tiket milik sesi
                // hari lain tidak relevan buat petugas dan dulu menimbulkan
                // baris "belum dibuka" yang panjang. KECUALI admin sudah
                // mengatur jadwal manualnya — perubahan manual = sinyal sengaja
                // (mis. pre-check-in hari sebelumnya) dan barisnya tetap tampil.
                $pivot = $pivotPerTiket[$row['id']] ?? null;
                if ($pivot?->checkin_mulai && $pivot?->checkin_selesai) {
                    return true;
                }

                $sesiTiket = $sesiPerTiket[$row['id']] ?? null;
                if ($sesiTiket === null) {
                    return true;
                }

                return ($sesiTiket->tanggal_mulai?->isSameDay($sekarang) ?? false)
                    || ($sesiTiket->tanggal_selesai?->isSameDay($sekarang) ?? false);
            })
            ->values()
            // Urutan baris: yang sedang dibuka paling atas, lalu yang paling
            // dekat waktu buka, sisanya (sudah ditutup / tanpa jadwal) di bawah.
            // Sebelumnya hanya urut jam masuk, jadi kategori yang sudah tutup
            // (jam paling pagi) menangkring di atas yang bentar lagi buka.
            ->sort(function (array $a, array $b): int {
                $poin = function (array $row): array {
                    $gelombang = match ($row['status']) {
                        'dibuka' => 0,
                        'belum_dibuka' => 1,
                        default => 2,
                    };

                    return [
                        $gelombang,
                        $gelombang === 1 ? $row['_urutan_buka'] : 0,
                    ];
                };

                return $poin($a) <=> $poin($b);
            })
            ->map(function (array $row): array {
                unset($row['_urutan_buka']);

                return $row;
            })
            ->values();

        return response()->json([
            'data' => $sessions->map(fn (EventSession $session) => [
                'id' => $session->id,
                'label' => $session->label,
                'nama_session' => $session->nama_session,
                'tanggal_mulai' => $session->tanggal_mulai?->toIso8601String(),
                'tanggal_selesai' => $session->tanggal_selesai?->toIso8601String(),
                'total_pass' => $session->total_pass,
                'total_hadir' => $session->total_hadir,
                'status_waktu' => JadwalMasuk::statusSesi($session->tanggal_mulai, $session->tanggal_selesai, $sekarang),
                'scan_tersedia' => $tersedia[$session->id],
            ])->values(),
            'kategori' => $kategori,
            'jadwal_checkin' => $jadwal,
            'scan_tersedia' => $sessions->isEmpty() || $tanpaSesiTerbuka || in_array(true, $tersedia, true),
            'sesi_aktif_id' => $sesiAktif?->id,
            'sesi_bawaan_id' => $sesiBawaan?->id,
            'ada_jadwal_sesi' => $adaJadwalSesi,
            'sekarang' => $sekarang->toIso8601String(),
            'buka_lebih_awal_menit' => JadwalMasuk::menitBukaLebihAwal(),
        ]);
    }

    public function updateSchedule(Request $request, Event $event)
    {
        $this->authorizeEvent($request, $event);

        $format = JadwalMasuk::FORMAT_CHECKIN;
        $data = $request->validate([
            'session_id' => ['required', 'integer'],
            'ticket_type_id' => ['required', 'integer'],
            'checkin_mulai' => ['present', 'nullable', 'required_with:checkin_selesai', 'date_format:'.$format],
            'checkin_selesai' => ['present', 'nullable', 'required_with:checkin_mulai', 'date_format:'.$format, 'after:checkin_mulai'],
        ]);

        $session = $event->sessions()->findOrFail($data['session_id']);
        $ticketTypes = $session->ticketTypes();
        $ticketTypes->where('ticket_types.event_id', $event->id)->findOrFail($data['ticket_type_id']);

        $ticketTypes->updateExistingPivot($data['ticket_type_id'], [
            'checkin_mulai' => JadwalMasuk::waktuCheckin($data['checkin_mulai'])?->toDateTimeString(),
            'checkin_selesai' => JadwalMasuk::waktuCheckin($data['checkin_selesai'])?->toDateTimeString(),
        ]);

        return response()->json(['message' => 'Jadwal check-in tersimpan.']);
    }

    private function jamKategoriTerbuka(TicketType $ticketType, CarbonInterface $sekarang): bool
    {
        return in_array(JadwalMasuk::statusJam(
            JadwalMasuk::jamBukaEfektif($ticketType->jam_masuk_mulai),
            $ticketType->jam_masuk_selesai,
            $sekarang,
        ), [null, 'dalam'], true);
    }

    public function scan(Request $request, CheckinService $service)
    {
        $data = $request->validate([
            'event_id' => ['required', 'exists:events,id'],
            // Sesi TIDAK wajib lagi: sesi pencatatan diambil dari QR itu sendiri
            // (lihat CheckinService::scan). Parameter ini hanya cadangan untuk
            // event yang tanggal sesinya belum diisi.
            'session_id' => ['nullable', 'exists:event_sessions,id'],
            'kode_qr' => ['required', 'string'],
            // Gate & staff wajib milik organizer ini. Catatan: tabel staff
            // bernama `staff` (tunggal) — "staff" dianggap kata tak berbilang,
            // jadi `exists:staffs,id` akan mencari tabel yang tidak ada.
            'gate_id' => ['nullable', Rule::exists('gates', 'id')->where('organizer_id', $this->organizerId($request))],
            'staff_id' => ['nullable', Rule::exists('staff', 'id')->where('organizer_id', $this->organizerId($request))],
        ], [
            'gate_id.exists' => 'Gate itu bukan milikmu.',
            'staff_id.exists' => 'Staff itu bukan milikmu.',
        ]);

        $event = Event::where('organizer_id', $this->organizerId($request))->findOrFail($data['event_id']);
        $session = isset($data['session_id'])
            ? EventSession::where('event_id', $event->id)->find($data['session_id'])
            : null;

        if ($request->user()->isStaff()) {
            // Login staff memakai identitas akun sendiri. Jangan percaya staff_id
            // atau gate_id dari browser: keduanya dapat dipalsukan oleh klien.
            $staff = $this->requireLinkedStaff($request, $event);
            $gate = $staff->gate;
        } else {
            $gate = isset($data['gate_id']) ? Gate::find($data['gate_id']) : null;
            $staff = isset($data['staff_id']) ? Staff::find($data['staff_id']) : null;
        }

        $result = $service->scan($event, $session, $data['kode_qr'], $gate, $staff, enforceStaffSessions: $request->user()->isStaff() && config('nontix.enforce_staff_sessions'));

        $pass = $result['pass'] ?? null;
        unset($result['pass']);

        $kategori = $pass?->ticket?->ticketType;

        return response()->json($result + [
            'sekarang' => now()->format('H:i'),
            'ticket' => $pass ? [
                'kode_tiket' => $pass->ticket?->kode_tiket,
                'nama_pemegang' => $pass->ticket?->nama_pemegang,
                'nama_tiket' => $kategori?->nama_tiket,
                'jam_masuk_mulai' => $kategori ? (JadwalMasuk::jam($kategori->jam_masuk_mulai) ?: null) : null,
                'jam_masuk_selesai' => $kategori ? (JadwalMasuk::jam($kategori->jam_masuk_selesai) ?: null) : null,
                'label_jam' => $kategori ? JadwalMasuk::labelJam($kategori->jam_masuk_mulai, $kategori->jam_masuk_selesai) : null,
                'sesi_label' => $pass->session?->label,
                'sesi_nama' => $pass->session?->nama_session,
            ] : null,
        ]);
    }

    public function attendance(Request $request)
    {
        $data = $request->validate([
            'event_id' => ['required', 'exists:events,id'],
            'session_id' => ['nullable', 'exists:event_sessions,id'],
        ]);

        $event = Event::where('organizer_id', $this->organizerId($request))->findOrFail($data['event_id']);

        $sessions = $event->sessions()
            ->withCount([
                'ticketPasses as total_pass',
                'ticketPasses as total_hadir' => fn ($q) => $q->where('status_kehadiran', 'hadir'),
            ])
            ->get()
            ->map(fn (EventSession $session) => [
                'id' => $session->id,
                'label' => $session->label,
                'nama_session' => $session->nama_session,
                'total_pass' => $session->total_pass,
                'total_hadir' => $session->total_hadir,
                'persentase' => $session->total_pass > 0
                    ? round(($session->total_hadir / $session->total_pass) * 100)
                    : 0,
            ]);

        // Rekap kehadiran per KATEGORI tiket. Populasi = ticket_passes yang sudah
        // terbit (hanya dibuat untuk order lunas, lihat OrderService::generateTickets),
        // jadi totalnya konsisten dengan angka "Total Tiket" di kartu statistik.
        // Kategori yang belum ada penjualan tetap dikirim dengan angka 0 supaya
        // daftarnya tidak pernah "menghilang" dari mata partner.
        $kategori = TicketType::query()
            ->where('event_id', $event->id)
            ->with('sessions:id')
            ->orderBy('nama_tiket')
            ->get(['id', 'nama_tiket'])
            ->mapWithKeys(fn (TicketType $ticketType) => [
                $ticketType->id => [
                    'id' => $ticketType->id,
                    'nama_tiket' => $ticketType->nama_tiket,
                    'session_ids' => $ticketType->sessions->modelKeys(),
                    'total_pass' => 0,
                    'total_hadir' => 0,
                    'persentase' => 0,
                    // Rincian per sesi; kunci = event_session_id ("tanpa_sesi" bila null).
                    'per_sesi' => [],
                ],
            ])
            ->all();

        // Satu query agregat untuk semua kombinasi kategori x sesi (anti N+1).
        $perKategoriSesi = DB::table('ticket_passes')
            ->join('tickets', 'tickets.id', '=', 'ticket_passes.ticket_id')
            ->join('orders', 'orders.id', '=', 'tickets.order_id')
            ->where('orders.event_id', $event->id)
            ->groupBy('tickets.ticket_type_id', 'ticket_passes.event_session_id')
            ->selectRaw(
                'tickets.ticket_type_id, ticket_passes.event_session_id, '
                .'COUNT(*) as total_pass, '
                .'SUM(CASE WHEN ticket_passes.status_kehadiran = ? THEN 1 ELSE 0 END) as total_hadir',
                ['hadir'],
            )
            ->get();

        foreach ($perKategoriSesi as $baris) {
            $id = (int) $baris->ticket_type_id;

            if (! isset($kategori[$id])) {
                continue; // kategori milik event lain / sudah dihapus
            }

            $kunci = $baris->event_session_id === null ? 'tanpa_sesi' : (string) $baris->event_session_id;
            $pass = (int) $baris->total_pass;
            $hadir = (int) $baris->total_hadir;

            $kategori[$id]['total_pass'] += $pass;
            $kategori[$id]['total_hadir'] += $hadir;
            $kategori[$id]['per_sesi'][$kunci] = [
                'total_pass' => $pass,
                'total_hadir' => $hadir,
            ];
        }

        $kategori = array_values(array_map(function (array $baris) {
            $baris['persentase'] = $baris['total_pass'] > 0
                ? (int) round(($baris['total_hadir'] / $baris['total_pass']) * 100)
                : 0;

            return $baris;
        }, $kategori));

        $checkins = Checkin::where('event_id', $event->id)
            ->when($data['session_id'] ?? null, fn ($q, $v) => $q->where('event_session_id', $v))
            ->with([
                'session:id,label,nama_session', 'gate:id,nama_gate', 'staff:id,nama,peran',
                'ticketPass:id,ticket_id', 'ticketPass.ticket:id,ticket_type_id', 'ticketPass.ticket.ticketType:id,nama_tiket',
            ])
            ->latest('checked_in_at')
            ->get()
            ->map(function (Checkin $checkin) {
                $ticket = $checkin->ticketPass?->ticket;
                $checkin->ticket_type_id = $ticket?->ticket_type_id;
                $checkin->nama_tiket = $ticket?->ticketType?->nama_tiket;

                return $checkin->unsetRelation('ticketPass');
            });

        return response()->json([
            'sessions' => $sessions,
            'kategori' => $kategori,
            'checkins' => $checkins,
        ]);
    }

    private function requireLinkedStaff(Request $request, Event $event): Staff
    {
        $staff = Staff::where('user_id', $request->user()->id)
            ->where('organizer_id', $event->organizer_id)
            ->where('status', 'aktif')
            ->first();

        abort_if(! $staff, 403, 'Akun petugas tidak aktif atau belum terhubung.');
        abort_if(! $staff->gate, 403, 'Petugas belum ditugaskan ke gate.');
        abort_if($staff->gate && $staff->gate->status->value !== 'aktif', 403, 'Gate petugas sedang nonaktif.');
        abort_if($staff->gate?->event_id && $staff->gate->event_id !== $event->id, 403, 'Event ini tidak ditugaskan ke gate petugas.');

        return $staff;
    }
}
