<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'nama_event' => $this->nama_event,
            'kategori' => $this->kategori,
            'deskripsi' => $this->deskripsi,
            'hero_image_url' => $this->hero_image_url,
            'tanggal_mulai' => $this->tanggal_mulai?->toIso8601String(),
            'tanggal_selesai' => $this->tanggal_selesai?->toIso8601String(),
            'lokasi' => $this->lokasi,
            'syarat_ketentuan' => $this->syarat_ketentuan,
            'sembunyikan_sisa_kuota' => (bool) $this->sembunyikan_sisa_kuota,
            'status' => $this->status?->value,
            'organizer' => $this->whenLoaded('organizer', fn () => [
                'id' => $this->organizer->id,
                'nama_penyelenggara' => $this->organizer->nama_penyelenggara,
                'logo_url' => $this->organizer->logo_url,
            ]),
            'sessions' => EventSessionResource::collection($this->whenLoaded('sessions')),
            // Tiket nonaktif hanya disembunyikan dari PUBLIK. Partner tetap
            // harus melihatnya di halaman kelola — kalau tidak, tiket yang
            // dinonaktifkan akan hilang dari pandangannya dan tidak bisa
            // diaktifkan kembali. Resource ini dipakai dua-duanya, jadi
            // pembedaannya lewat permintaan yang sedang berjalan.
            'tiket' => TicketTypeResource::collection($this->whenLoaded('ticketTypes', function () {
                $semua = $this->ticketTypes->values();

                // Partner melihat semua tiket, termasuk yang tersembunyi —
                // supaya bisa ditampilkan kembali.
                if (request()->is('api/partner/*')) {
                    return $semua;
                }

                // Link checkout langsung (api/events/{slug}/tiket/{ticketSlug})
                // sengaja MENAMPILKAN tiket sembunyi — itulah fungsinya:
                // membuka satu tiket tertentu tanpa daftar tiket lain.
                // Controller sudah pre-filter tiket (status aktif + slug cocok);
                // resource cukup mengembalikan apa yang sudah dipilih.
                if (request()->attributes->get('checkout_tiket') === true) {
                    return $semua;
                }

                // Publik: buang yang berhenti dijual, yang disembunyikan,
                // dan addon. Addon disajikan terpisah lewat field `addons`;
                // backend hanya mengizinkannya bersama tiket utama pasangannya
                // atau lewat alur addon dengan kode order yang memenuhi syarat.
                // Status nonaktif menghentikan penjualan; sembunyi hanya menyembunyikan
                // tiket dari daftar publik dan tidak memblokir link khusus/penjualan manual.
                return $semua
                    ->where('status', 'aktif')
                    ->where('sembunyi', false)
                    ->where('is_addon', false)
                    ->values();
            })),
            'addons' => $this->whenLoaded('addonTypes', function () {
                $addons = $this->addonTypes
                    ->where('status', 'aktif')
                    ->whereNotNull('addon_for_ticket_type_id');

                if (request()->attributes->get('checkout_tiket') === true) {
                    $primaryIds = $this->ticketTypes->pluck('id')->all();
                    $addons = $addons->whereIn('addon_for_ticket_type_id', $primaryIds);
                }

                return TicketTypeResource::collection($addons->values());
            }),
            'formFields' => $this->whenLoaded('formFields', fn () => $this->formFields
                ->where('status', 'aktif')
                ->values()
                ->map(fn ($f) => [
                    'id' => $f->id,
                    'label' => $f->label,
                    'key' => $f->key,
                    'tipe' => $f->tipe,
                    'wajib' => (bool) $f->wajib,
                    'urutan' => $f->urutan,
                    'ticket_type_id' => $f->ticket_type_id,
                    'ticket_type_ids' => $f->ticket_type_ids,
                ])),
            'total_sisa_kuota' => $this->whenLoaded('ticketTypes', function () {
                $q = $this->ticketTypes;
                if (! request()->is('api/partner/*') && request()->attributes->get('checkout_tiket') !== true) {
                    $q = $q->where('status', 'aktif');
                }

                return (int) $q->sum('sisa_kuota');
            }),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
