<?php

namespace App\Http\Controllers\Api\Partner;

use App\Http\Resources\TicketTypeResource;
use App\Models\Event;
use App\Models\FormField;
use App\Models\TicketType;
use App\Support\StockLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TicketTypeController extends PartnerController
{
    public function index(Request $request)
    {
        $query = TicketType::query()
            ->whereHas('event', fn ($q) => $q->where('organizer_id', $this->organizerId($request)))
            ->with('sessions')
            ->when($request->query('event_id'), fn ($q, $v) => $q->where('event_id', $v))
            ->orderBy('event_id')
            ->orderBy('harga');

        return TicketTypeResource::collection($query->get());
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $event = Event::where('organizer_id', $this->organizerId($request))->findOrFail($data['event_id']);
        $this->validateAddonPair($data, (int) $event->id);

        // sisa_kuota = angka turunan: kategori baru selalu mulai dengan kuota penuh.
        $data['sisa_kuota'] = $data['kuota'];

        // Transaksi: kalau sesi ditolak (Fase 3), baris kategori ikut dibatalkan
        // supaya tidak tertinggal kategori "yatim" yang tanpa sesi.
        $ticketType = DB::transaction(function () use ($event, $data, $request) {
            $ticketType = $event->ticketTypes()->create($data);
            $this->syncSessionsTo($ticketType, $request->input('session_ids', []));

            return $ticketType;
        });

        StockLedger::record($ticketType, $ticketType->sisa_kuota, StockLedger::CREATED);

        return (new TicketTypeResource($ticketType->fresh('sessions')))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, TicketType $ticketType)
    {
        $this->authorizeTicket($request, $ticketType);

        return new TicketTypeResource($ticketType->load('sessions'));
    }

    public function update(Request $request, TicketType $ticketType)
    {
        $this->authorizeTicket($request, $ticketType);

        $data = $this->validated($request, partial: true);
        if (array_key_exists('event_id', $data) && (int) $data['event_id'] !== (int) $ticketType->event_id) {
            throw ValidationException::withMessages(['event_id' => 'Jenis tiket tidak bisa dipindahkan ke event lain.']);
        }
        unset($data['event_id']);
        $this->validateAddonPair($data, (int) $ticketType->event_id, $ticketType);

        $kuotaLama = $ticketType->kuota;
        $sisaLama = $ticketType->sisa_kuota;

        // sisa_kuota tidak bisa dikirim klien (lihat validated()). Kalau kuota
        // diubah, sisa dihitung ulang supaya tiket yang sudah terjual tetap
        // terhitung: terjual = kuota_lama - sisa_lama.
        if (array_key_exists('kuota', $data)) {
            $terjual = $kuotaLama - $sisaLama;
            $data['sisa_kuota'] = max(0, $data['kuota'] - $terjual);
        }

        // Transaksi: perubahan field dan perubahan sesi harus sukses bersama-sama,
        // supaya penolakan sesi (Fase 3) tidak menyisakan perubahan setengah jalan.
        DB::transaction(function () use ($request, $ticketType, $data) {
            $ticketType->update($data);

            if ($request->has('session_ids')) {
                $this->syncSessionsTo($ticketType, $request->input('session_ids', []));
            }
        });

        $ticketType->refresh();

        if ($ticketType->sisa_kuota !== $sisaLama) {
            StockLedger::record(
                $ticketType,
                $ticketType->sisa_kuota - $sisaLama,
                StockLedger::QUOTA_EDIT,
                "kuota {$kuotaLama} -> {$ticketType->kuota}",
            );
        }

        return new TicketTypeResource($ticketType->fresh('sessions'));
    }

    public function destroy(Request $request, TicketType $ticketType)
    {
        $this->authorizeTicket($request, $ticketType);

        // PENGAMAN: FK tickets.ticket_type_id memakai cascadeOnDelete, sehingga
        // menghapus kategori tiket akan IKUT MENGHAPUS semua tiket + QR pembeli
        // yang sudah dibeli untuk kategori ini (dipanggil form event saat partner
        // menekan tombol hapus pada baris kategori).
        $jumlahTiket = $ticketType->tickets()->count();

        if ($jumlahTiket > 0) {
            $jumlahPesanan = $ticketType->tickets()->distinct()->count('order_id');

            return response()->json([
                'message' => "Kategori \"{$ticketType->nama_tiket}\" tidak bisa dihapus karena sudah ada {$jumlahTiket} tiket terjual "
                    ."dari {$jumlahPesanan} pesanan. Menghapusnya akan ikut menghapus QR pembeli. "
                    .'Kalau tiketnya sudah tidak dijual, ubah statusnya menjadi nonaktif.',
                'kode' => 'kategori_punya_tiket',
                'jumlah_tiket' => $jumlahTiket,
                'jumlah_pesanan' => $jumlahPesanan,
            ], 409);
        }

        DB::transaction(function () use ($ticketType) {
            $ticketType = TicketType::whereKey($ticketType->id)->lockForUpdate()->firstOrFail();
            $ticketId = (int) $ticketType->id;

            $fields = FormField::whereJsonContains('ticket_type_ids', $ticketId)
                ->orWhere(fn ($query) => $query->whereNull('ticket_type_ids')->where('ticket_type_id', $ticketId))
                ->lockForUpdate()->get();

            foreach ($fields as $field) {
                $field->update([
                    'ticket_type_id' => null,
                    // [] matches no tickets; null would make the field apply to all tickets.
                    'ticket_type_ids' => array_values(array_diff($field->targetTicketIds(), [$ticketId])),
                ]);
            }

            $ticketType->delete();
        }, 3);

        return response()->json(['message' => 'Jenis tiket dihapus.']);
    }

    public function syncSessions(Request $request, TicketType $ticketType)
    {
        $this->authorizeTicket($request, $ticketType);

        $data = $request->validate([
            'session_ids' => ['present', 'array', 'min:1'],
            'session_ids.*' => ['integer'],
        ], [
            'session_ids.min' => 'Kategori tiket harus punya minimal 1 sesi supaya tiketnya bisa dipakai check-in.',
        ]);

        $this->syncSessionsTo($ticketType, $data['session_ids']);

        return new TicketTypeResource($ticketType->fresh('sessions'));
    }

    private function syncSessionsTo(TicketType $ticketType, array $sessionIds): void
    {
        $valid = $ticketType->event->sessions()
            ->whereIn('id', $sessionIds)
            ->pluck('id')
            ->all();

        // FASE 3: kategori WAJIB punya minimal 1 sesi. Kategori tanpa sesi
        // menghasilkan pass dengan event_session_id = NULL, dan pass seperti itu
        // tidak bisa dipakai check-in di gate mana pun -> tiket pembeli jadi mati.
        // Dijaga di sini juga supaya berlaku untuk SEMUA jalur (store/update/sync).
        if ($valid === []) {
            throw ValidationException::withMessages([
                'session_ids' => $sessionIds === []
                    ? "Kategori \"{$ticketType->nama_tiket}\" harus punya minimal 1 sesi. "
                        .'Pilih minimal satu hari/sesi supaya tiketnya bisa dipakai check-in.'
                    : "Sesi yang dipilih untuk kategori \"{$ticketType->nama_tiket}\" tidak ditemukan "
                        ."di event \"{$ticketType->event->nama_event}\". Pilih sesi yang benar.",
            ]);
        }

        $ticketType->sessions()->sync($valid);
        $ticketType->update(['is_bundle' => count($valid) > 1]);
    }

    private function authorizeTicket(Request $request, TicketType $ticketType): void
    {
        abort_if(
            $ticketType->event->organizer_id !== $this->organizerId($request),
            403,
            'Jenis tiket ini bukan milikmu.',
        );
    }

    private function validateAddonPair(array &$data, int $eventId, ?TicketType $current = null): void
    {
        $isAddon = (bool) ($data['is_addon'] ?? $current?->is_addon ?? false);
        $hasParentInput = array_key_exists('addon_for_ticket_type_id', $data);
        $parentId = $hasParentInput
            ? $data['addon_for_ticket_type_id']
            : $current?->addon_for_ticket_type_id;

        if (! $isAddon) {
            if ($parentId !== null) {
                throw ValidationException::withMessages([
                    'addon_for_ticket_type_id' => 'Hanya tiket addon yang boleh memiliki pasangan tiket utama.',
                ]);
            }

            if (! $current || array_key_exists('is_addon', $data) || $hasParentInput) {
                $data['addon_for_ticket_type_id'] = null;
            }

            return;
        }

        if ($current && $current->addonTypes()->exists()) {
            throw ValidationException::withMessages([
                'is_addon' => 'Tiket utama yang sudah menjadi pasangan addon tidak bisa diubah menjadi addon.',
            ]);
        }

        if (! $parentId) {
            throw ValidationException::withMessages([
                'addon_for_ticket_type_id' => 'Pilih satu jenis tiket utama sebagai pasangan addon ini.',
            ]);
        }

        $parent = TicketType::query()
            ->where('event_id', $eventId)
            ->where('is_addon', false)
            ->where('status', 'aktif')
            ->find($parentId);

        if (! $parent || ($current && (int) $parent->id === (int) $current->id)) {
            throw ValidationException::withMessages([
                'addon_for_ticket_type_id' => 'Pasangan harus berupa tiket utama aktif dari event yang sama.',
            ]);
        }

        $data['addon_for_ticket_type_id'] = (int) $parent->id;
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'event_id' => ['bail', $required, 'integer', 'exists:events,id'],
            'nama_tiket' => [$required, 'string', 'max:150'],
            'harga' => [$required, 'numeric', 'min:0'],
            'kuota' => [$required, 'integer', 'min:1'],
            // 'sisa_kuota' SENGAJA tidak diterima dari request: itu angka
            // turunan (kuota - tiket terpakai) dan hanya boleh diubah oleh
            // alur order + nontix:reconcile-stock. Menerimanya dari klien
            // pernah membuat kuota nyangkut.
            'max_per_order' => ['nullable', 'integer', 'min:1'],
            'jam_masuk_mulai' => ['nullable', 'date_format:H:i'],
            // Jam selesai tidak boleh sama dengan jam mulai (jendela 0 detik).
            // Jam selesai yang LEBIH KECIL dari jam mulai tetap sah — itu jendela
            // yang melewati tengah malam, mis. 22:00–02:00.
            'jam_masuk_selesai' => array_filter([
                'nullable',
                'date_format:H:i',
                $request->filled('jam_masuk_mulai') && $request->filled('jam_masuk_selesai')
                    ? 'different:jam_masuk_mulai'
                    : null,
            ]),
            'gambar_url' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', 'in:aktif,nonaktif'],
            // Sembunyikan dari halaman publik tanpa menghentikan penjualan.
            // Dipakai untuk tiket khusus (undangan / komplementer / OTS) yang
            // tetap dijual lewat penjualan manual.
            'sembunyi' => ['sometimes', 'boolean'],
            'is_addon' => ['sometimes', 'boolean'],
            'addon_for_ticket_type_id' => ['sometimes', 'nullable', 'integer', 'exists:ticket_types,id'],
        ]);
    }
}
