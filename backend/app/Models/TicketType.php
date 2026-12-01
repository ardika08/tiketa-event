<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class TicketType extends Model
{
    use HasFactory;

    protected $fillable = [
        'event_id',
        'nama_tiket',
        'slug',
        'harga',
        'kuota',
        'sisa_kuota',
        'max_per_order',
        'jam_masuk_mulai',
        'jam_masuk_selesai',
        'gambar_url',
        'is_bundle',
        'is_addon',
        'addon_for_ticket_type_id',
        'status',
        // Tersembunyi dari halaman publik, tapi masih bisa dijual manual.
        'sembunyi',
    ];

    /**
     * Tiket baru tampil di publik sampai partner menyembunyikannya.
     *
     * Default dideklarasikan di model, bukan hanya di kolom DB, supaya
     * instance yang baru dibuat lewat create() tapi belum di-refresh sudah
     * punya nilai false — tanpa ini `sembunyi` terbaca null.
     */
    protected static function booted(): void
    {
        static::creating(function (TicketType $ticket): void {
            if (empty($ticket->slug)) {
                $ticket->slug = static::uniqueSlug($ticket->event_id, $ticket->nama_tiket);
            }
        });
    }

    public static function uniqueSlug(int $eventId, string $name): string
    {
        $base = Str::slug($name) ?: 'tiket';
        $slug = $base;
        $suffix = 2;

        while (static::where('event_id', $eventId)->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    protected $attributes = [
        'sembunyi' => false,
    ];

    protected function casts(): array
    {
        return [
            'harga' => 'decimal:2',
            'is_bundle' => 'boolean',
            // Penanda tipe addon; validasi checkout mengharuskan tiket utama
            // pasangannya ada. Cast eksplisit supaya nilai DB boolean, bukan
            // 0/1 yang truthy di JSON/JavaScript.
            'is_addon' => 'boolean',
            // boolean() eksplisit supaya nilai dari DB tetap true/false, bukan
            // 1/0 atau string "0" yang ternyata truthy di JavaScript.
            'sembunyi' => 'boolean',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function addonForTicketType(): BelongsTo
    {
        return $this->belongsTo(self::class, 'addon_for_ticket_type_id');
    }

    public function addonTypes(): HasMany
    {
        return $this->hasMany(self::class, 'addon_for_ticket_type_id');
    }

    public function sessions(): BelongsToMany
    {
        return $this->belongsToMany(EventSession::class, 'event_session_ticket_type');
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function hasStock(int $qty): bool
    {
        return $this->sisa_kuota >= $qty;
    }
}
