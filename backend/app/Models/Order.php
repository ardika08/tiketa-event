<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Order extends Model
{
    use HasFactory;

    /** Pembelian lewat gateway pembayaran (alur normal pembeli). */
    public const SUMBER_ONLINE = 'online';

    /** Diinput partner: OTS, tunai, atau transfer langsung. */
    public const SUMBER_MANUAL = 'manual';

    protected $fillable = [
        'event_id',
        'addon_dari_order_id',
        'kode_order',
        'nama_pembeli',
        'email',
        'whatsapp',
        'instagram',
        'tiktok',
        'threads',
        'form_data',
        'voucher_id',
        'kode_voucher',
        'subtotal',
        'diskon',
        'total_harga',
        'biaya_layanan',
        'gateway',
        'status',
        'batas_bayar',
        'paid_at',
        'sumber',
        'metode_bayar',
        'catatan_manual',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'form_data' => 'array',
            'subtotal' => 'decimal:2',
            'diskon' => 'decimal:2',
            'total_harga' => 'decimal:2',
            'biaya_layanan' => 'decimal:2',
            'status' => OrderStatus::class,
            'batas_bayar' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            if (empty($order->kode_order)) {
                $order->kode_order = 'NTX-'.strtoupper(Str::random(6));
            }
        });
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * Pesanan induk kalau pesanan ini adalah pembelian addon.
     * Null berarti pesanan biasa.
     */
    public function addonDari(): BelongsTo
    {
        return $this->belongsTo(self::class, 'addon_dari_order_id');
    }

    /** Pesanan addon yang lahir dari pesanan ini. */
    public function addonOrders(): HasMany
    {
        return $this->hasMany(self::class, 'addon_dari_order_id');
    }

    public function isAddon(): bool
    {
        return $this->addon_dari_order_id !== null;
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function hasOnlyCancelledPasses(): bool
    {
        return $this->tickets()->whereHas('passes', fn ($passes) => $passes->whereNotNull('cancelled_at'))->exists()
            && ! $this->tickets()->whereHas('passes', fn ($passes) => $passes->whereNull('cancelled_at'))->exists();
    }

    public function isPending(): bool
    {
        return $this->status === OrderStatus::PENDING;
    }

    public function isPaid(): bool
    {
        return $this->status === OrderStatus::PAID;
    }

    /** Diinput partner lewat "Jual Tiket Manual" (tanpa gateway). */
    public function isManual(): bool
    {
        return $this->sumber === self::SUMBER_MANUAL;
    }

    /**
     * Satu-satunya asal-usul status "lunas".
     *
     * Order online lunas lewat webhook gateway (ada baris payments provider
     * mayar). Order manual tidak punya itu — yang menentukan adalah penjualan
     * manual yang dicatat partner. Dipakai untuk memilih template email supaya
     * pembeli manual tidak menerima klaim "Pembayaran Berhasil" padahal uangnya
     * dibayar tunai/transfer ke panitia.
     */
    public function lunasLewatGateway(): bool
    {
        if ($this->isManual()) {
            return false;
        }

        // Kalau ada baris pembayaran manual di order non-manual, itu penanda
        // eksplisit bahwa uangnya tidak lewat gateway.
        if ($this->payments()->where('provider', 'manual')->exists()) {
            return false;
        }

        // Selain itu, order lunas non-manual selalu lahir dari webhook gateway.
        // Tidak mensyaratkan baris payments "berhasil" karena pembayaran yang
        // dicatat lewat jalur simulasi/rekonsiliasi tetap pesanan online.
        return true;
    }

    /** Partner yang menginput order manual. */
    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Order pending yang sudah melewati batas bayar.
     *
     * $graceMinutes = masa tenggang: order baru dianggap kadaluarsa setelah
     * batas_bayar + grace, supaya pembayaran yang masuk mepet deadline
     * (webhook telat) masih sempat ditandai lunas.
     */
    public function scopeExpired(Builder $query, int $graceMinutes = 0): Builder
    {
        return $query->where('status', OrderStatus::PENDING)
            ->whereNotNull('batas_bayar')
            ->where('batas_bayar', '<', now()->subMinutes(max(0, $graceMinutes)));
    }
}
