<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TicketTypeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_id' => $this->event_id,
            'nama_tiket' => $this->nama_tiket,
            // Dipakai untuk link checkout langsung: /checkout/{eventSlug}/{ticketSlug}
            'slug' => $this->slug,
            'harga' => (float) $this->harga,
            'kuota' => $this->kuota,
            'sisa_kuota' => $this->sisa_kuota,
            'max_per_order' => $this->max_per_order,
            'jam_masuk_mulai' => $this->jam_masuk_mulai ? substr($this->jam_masuk_mulai, 0, 5) : null,
            'jam_masuk_selesai' => $this->jam_masuk_selesai ? substr($this->jam_masuk_selesai, 0, 5) : null,
            'terjual_lunas' => (int) ($this->terjual_lunas ?? 0),
            'gambar_url' => $this->gambar_url,
            'is_bundle' => (bool) $this->is_bundle,
            'status' => $this->status,
            // Partner butuh tahu tiketnya disembunyikan dari publik atau tidak.
            'sembunyi' => (bool) $this->sembunyi,
            // Addon terikat pada satu kategori tiket utama.
            'is_addon' => (bool) $this->is_addon,
            'addon_for_ticket_type_id' => $this->addon_for_ticket_type_id,
            'session_ids' => $this->whenLoaded('sessions', fn () => $this->sessions->pluck('id')->values()->all()),
            'sessions' => EventSessionResource::collection($this->whenLoaded('sessions')),
        ];
    }
}
