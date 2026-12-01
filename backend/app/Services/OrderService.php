<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Jobs\SendOrderPaidEmail;
use App\Models\EmailLog;
use App\Models\Event;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Ticket;
use App\Models\TicketPass;
use App\Models\TicketType;
use App\Models\Voucher;
use App\Support\Code;
use App\Support\StockLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class OrderService
{
    public function __construct(
        private VoucherService $vouchers,
        private PaymentManager $payments,
    ) {}

    /**
     * Buat order baru: validasi kuota, reservasi sisa kuota, hitung total.
     * Tiket + QR baru dibuat setelah pembayaran lunas (lihat markPaid).
     *
     * @param  array<int, array{ticket_type_id:int, jumlah:int}>  $items
     * @param  array<string, mixed>  $buyer
     */
    public function create(Event $event, array $buyer, array $items, ?string $voucherCode = null): Order
    {
        if (empty($items)) {
            throw ValidationException::withMessages(['items' => 'Pilih minimal satu tiket.']);
        }

        // Gabungkan baris dengan jenis tiket sama agar batas kuota dan max_per_order
        // tidak bisa dilewati dengan mengirim ID yang sama beberapa kali.
        $items = collect($items)
            ->groupBy(fn ($row) => (int) $row['ticket_type_id'])
            ->map(fn ($rows, $ticketTypeId) => [
                'ticket_type_id' => (int) $ticketTypeId,
                'jumlah' => (int) $rows->sum(fn ($row) => (int) $row['jumlah']),
            ])
            ->values()
            ->all();

        return DB::transaction(function () use ($event, $buyer, $items, $voucherCode) {
            $jumlahTiket = 0;
            $subtotal = 0;
            $resolved = [];

            foreach ($items as $row) {
                /** @var TicketType|null $ticketType */
                $ticketType = TicketType::where('event_id', $event->id)
                    ->lockForUpdate()
                    ->find($row['ticket_type_id']);

                if (! $ticketType) {
                    throw ValidationException::withMessages(['items' => 'Jenis tiket tidak ditemukan pada event ini.']);
                }

                // Tiket nonaktif tidak boleh dibeli, walau ID-nya masih
                // dikirim dari halaman yang sudah lama terbuka.
                if ($ticketType->status !== 'aktif') {
                    throw ValidationException::withMessages([
                        'items' => "Tiket {$ticketType->nama_tiket} sudah tidak dijual.",
                    ]);
                }

                $jumlah = (int) $row['jumlah'];

                if ($jumlah < 1) {
                    throw ValidationException::withMessages(['items' => "Jumlah tiket {$ticketType->nama_tiket} tidak valid."]);
                }
                if (! $ticketType->is_addon && $jumlah > $ticketType->max_per_order) {
                    throw ValidationException::withMessages(['items' => "Maksimal {$ticketType->max_per_order} tiket untuk {$ticketType->nama_tiket} per pesanan."]);
                }
                if (! $ticketType->hasStock($jumlah)) {
                    throw ValidationException::withMessages(['items' => "Sisa kuota {$ticketType->nama_tiket} tidak mencukupi."]);
                }

                $subtotal += (float) $ticketType->harga * $jumlah;
                $jumlahTiket += $jumlah;
                $resolved[] = [$ticketType, $jumlah];
            }

            $quantitiesByType = collect($resolved)->mapWithKeys(
                fn (array $row) => [(int) $row[0]->id => (int) $row[1]],
            );
            $primaryRows = collect($resolved)->filter(fn (array $row) => ! $row[0]->is_addon);

            if ($primaryRows->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => 'Addon hanya bisa dibeli bersama tiket utama yang menjadi pasangannya.',
                ]);
            }

            foreach (collect($resolved)->filter(fn (array $row) => $row[0]->is_addon) as [$addon, $jumlahAddon]) {
                $parent = $addon->addon_for_ticket_type_id
                    ? TicketType::query()
                        ->where('event_id', $event->id)
                        ->where('is_addon', false)
                        ->where('status', 'aktif')
                        ->find($addon->addon_for_ticket_type_id)
                    : null;

                if (! $parent) {
                    throw ValidationException::withMessages([
                        'items' => "Addon {$addon->nama_tiket} belum memiliki pasangan tiket utama yang aktif.",
                    ]);
                }

                $jumlahUtama = (int) ($quantitiesByType[$parent->id] ?? 0);
                if ($jumlahUtama < 1) {
                    throw ValidationException::withMessages([
                        'items' => "Pilih tiket utama {$parent->nama_tiket} untuk membeli addon {$addon->nama_tiket}.",
                    ]);
                }
                $maksPerTiketUtama = $addon->max_per_order === null ? 1 : max(0, (int) $addon->max_per_order);
                $jumlahMaksAddon = $jumlahUtama * $maksPerTiketUtama;
                if ($jumlahAddon > $jumlahMaksAddon) {
                    throw ValidationException::withMessages([
                        'items' => "Jumlah addon {$addon->nama_tiket} melebihi batas {$maksPerTiketUtama} per tiket {$parent->nama_tiket}.",
                    ]);
                }

                $formData = $buyer['form_data'] ?? [];
                $holderNamesInput = $formData['ticket_holders'][$addon->id] ?? [];
                $holderNames = is_array($holderNamesInput)
                    ? array_values(array_map(static fn ($name) => is_string($name) ? trim($name) : '', $holderNamesInput))
                    : [];
                $invalidNames = count($holderNames) !== $jumlahAddon
                    || collect($holderNames)->contains(fn ($name) => $name === '' || mb_strlen($name) > 120);
                if ($invalidNames) {
                    throw ValidationException::withMessages([
                        "form_data.ticket_holders.{$addon->id}" => "Isi nama setiap peserta addon {$addon->nama_tiket} (maksimal 120 karakter).",
                    ]);
                }
                $formData['ticket_holders'][$addon->id] = $holderNames;
                $buyer['form_data'] = $formData;
            }

            $voucher = null;
            $diskon = 0.0;
            if ($voucherCode) {
                $voucher = $this->vouchers->resolve($voucherCode, $event, lockForUpdate: true);
                $diskon = $this->vouchers->discountForItems($voucher, $resolved);
            }

            $order = Order::create([
                'event_id' => $event->id,
                'nama_pembeli' => $buyer['nama'],
                'email' => $buyer['email'],
                'whatsapp' => $buyer['whatsapp'],
                'instagram' => $buyer['instagram'] ?? null,
                'tiktok' => $buyer['tiktok'] ?? null,
                'threads' => $buyer['threads'] ?? null,
                'form_data' => $buyer['form_data'] ?? null,
                'voucher_id' => $voucher?->id,
                'kode_voucher' => $voucher?->kode,
                'subtotal' => $subtotal,
                'diskon' => $diskon,
                'total_harga' => $subtotal - $diskon,
                'biaya_layanan' => (float) config('nontix.service_fee') * $jumlahTiket,
                'status' => OrderStatus::PENDING,
                'batas_bayar' => now()->addMinutes((int) config('nontix.order_expiry_minutes')),
            ]);

            foreach ($resolved as [$ticketType, $jumlah]) {
                $order->items()->create([
                    'ticket_type_id' => $ticketType->id,
                    'jumlah' => $jumlah,
                    'harga_satuan' => $ticketType->harga,
                    'subtotal' => (float) $ticketType->harga * $jumlah,
                ]);

                // Reservasi kuota selama order belum dibatalkan/dibayar.
                $ticketType->decrement('sisa_kuota', $jumlah);
                $ticketType->refresh();

                StockLedger::record($ticketType, -$jumlah, StockLedger::RESERVE, $order->kode_order);
            }

            if ($voucher) {
                $voucher->increment('terpakai');
            }

            return $order->fresh($this->relations());
        });
    }

    /**
     * Penjualan manual oleh partner: OTS, tunai, atau transfer langsung.
     *
     * Bedanya dengan create():
     *  - Tidak lewat gateway. Order langsung lunas (paid_at = sekarang) dan
     *    tiket + QR dibuat saat itu juga, karena uang sudah diterima di tangan.
     *  - Tidak ada batas bayar, jadi tidak ada order pending yang bisa kadaluarsa.
     *  - max_per_order tidak dipakai: penjualan di lokasi sering rombongan,
     *    batasnya cukup sisa kuota.
     *  - biaya_layanan TETAP dipungut (config service_fee x jumlah tiket) karena
     *    e-ticket-nya tetap dikirim lewat kuota email platform. Nilainya masuk
     *    laporan sebagai pengurang pendapatan partner (ReportService), jadi
     *    tidak perlu mekanisme penagihan terpisah.
     *
     * @param  array<int, array{ticket_type_id:int, jumlah:int}>  $items
     * @param  array<string, mixed>  $buyer
     */
    public function createManual(
        Event $event,
        array $buyer,
        array $items,
        string $metodeBayar,
        ?string $catatan = null,
        ?int $dibuatOleh = null,
    ): Order {
        if (empty($items)) {
            throw ValidationException::withMessages(['items' => 'Pilih minimal satu tiket.']);
        }

        $order = DB::transaction(function () use ($event, $buyer, $items, $metodeBayar, $catatan, $dibuatOleh) {
            $jumlahTiket = 0;
            $subtotal = 0.0;
            $resolved = [];

            foreach ($items as $row) {
                /** @var TicketType|null $ticketType */
                $ticketType = TicketType::where('event_id', $event->id)
                    ->lockForUpdate()
                    ->find($row['ticket_type_id']);

                if (! $ticketType) {
                    throw ValidationException::withMessages([
                        'items' => 'Jenis tiket tidak ditemukan pada event ini.',
                    ]);
                }

                // Penjualan manual pun tunduk pada status tiket: menjual tiket
                // yang sudah dinonaktifkan membuat laporan dan kuota kacau.
                if ($ticketType->status !== 'aktif') {
                    throw ValidationException::withMessages([
                        'items' => "Tiket {$ticketType->nama_tiket} sudah tidak dijual.",
                    ]);
                }

                $jumlah = (int) $row['jumlah'];

                if ($jumlah < 1) {
                    throw ValidationException::withMessages([
                        'items' => "Jumlah tiket {$ticketType->nama_tiket} tidak valid.",
                    ]);
                }

                if (! $ticketType->hasStock($jumlah)) {
                    throw ValidationException::withMessages([
                        'items' => "Sisa kuota {$ticketType->nama_tiket} tidak mencukupi (tersisa {$ticketType->sisa_kuota}).",
                    ]);
                }

                $subtotal += (float) $ticketType->harga * $jumlah;
                $jumlahTiket += $jumlah;
                $resolved[] = [$ticketType, $jumlah];
            }

            $total = $subtotal;

            $order = Order::create([
                'event_id' => $event->id,
                'nama_pembeli' => $buyer['nama'],
                'email' => $buyer['email'],
                'whatsapp' => $buyer['whatsapp'],
                'instagram' => $buyer['instagram'] ?? null,
                'tiktok' => $buyer['tiktok'] ?? null,
                'threads' => $buyer['threads'] ?? null,
                'subtotal' => $subtotal,
                'diskon' => 0,
                'total_harga' => $total,
                // Tetap dipungut: pengiriman e-ticket memakai kuota email platform.
                'biaya_layanan' => (float) config('nontix.service_fee') * $jumlahTiket,
                'status' => OrderStatus::PAID,
                'paid_at' => now(),
                'sumber' => Order::SUMBER_MANUAL,
                'metode_bayar' => $metodeBayar,
                'catatan_manual' => $catatan,
                'created_by' => $dibuatOleh,
            ]);

            foreach ($resolved as [$ticketType, $jumlah]) {
                $order->items()->create([
                    'ticket_type_id' => $ticketType->id,
                    'jumlah' => $jumlah,
                    'harga_satuan' => $ticketType->harga,
                    'subtotal' => (float) $ticketType->harga * $jumlah,
                ]);

                $ticketType->decrement('sisa_kuota', $jumlah);
                $ticketType->refresh();

                StockLedger::record($ticketType, -$jumlah, StockLedger::SALE, $order->kode_order);
            }

            // Tercatat sebagai pembayaran berhasil tanpa gateway, supaya detail
            // order tidak terlihat seperti "lunas tanpa jejak pembayaran".
            $order->payments()->create([
                'jumlah' => $total,
                'status' => PaymentStatus::SUCCESS,
                'paid_at' => now(),
                'metode' => $metodeBayar,
                'provider' => 'manual',
                'payload' => [
                    'sumber' => 'manual',
                    'oleh_user_id' => $dibuatOleh,
                    'catatan' => $catatan,
                ],
            ]);

            $this->generateTickets($order);

            return $order->fresh($this->relations());
        });

        SendOrderPaidEmail::dispatch($order->id, EmailLog::JENIS_MANUAL_ORDER);

        return $order;
    }

    /**
     * Tandai order lunas, buat tiket + QR, lalu kirim email invoice + e-ticket.
     */
    public function markPaid(Order $order, ?array $payload = null, ?string $metode = null): Order
    {
        if ($order->isPaid()) {
            return $order->fresh($this->relations());
        }

        if ($order->status !== OrderStatus::PENDING) {
            Log::warning('[Order] Pembayaran diterima untuk order non-pending', [
                'order' => $order->kode_order,
                'status' => $order->status->value,
            ]);

            return $order->fresh($this->relations());
        }

        DB::transaction(function () use ($order, $payload, $metode) {
            $order->update([
                'status' => OrderStatus::PAID,
                'paid_at' => now(),
            ]);

            $payment = $order->payments()->latest()->first();
            if ($payment) {
                $payment->update([
                    'status' => PaymentStatus::SUCCESS,
                    'paid_at' => now(),
                    'metode' => $metode ?? $payment->metode,
                    'payload' => $payload ?? $payment->payload,
                ]);
            }

            $this->generateTickets($order);
        });

        SendOrderPaidEmail::dispatch($order->id);

        return $order->fresh($this->relations());
    }

    /**
     * Restore a previously expired online order only after an operator has
     * verified the gateway session or payment. Re-reserves released stock atomically.
     *
     * @param  array<string, mixed>  $gatewayPayload  Verified Xendit session or payment
     */
    public function recoverExpiredPaid(Order $order, Payment $payment, array $gatewayPayload): string
    {
        $result = DB::transaction(function () use ($order, $payment, $gatewayPayload) {
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($lockedOrder->status === OrderStatus::PAID) {
                return 'already_paid';
            }

            if ($lockedOrder->status !== OrderStatus::EXPIRED) {
                throw new \RuntimeException('Hanya order kadaluarsa yang bisa dipulihkan oleh perintah ini.');
            }

            if ($lockedOrder->tickets()->exists()) {
                throw new \RuntimeException('Order kadaluarsa ini sudah memiliki tiket; pemulihan otomatis dihentikan untuk mencegah tiket ganda.');
            }

            $lockedPayment = Payment::whereKey($payment->id)
                ->where('order_id', $lockedOrder->id)
                ->where('provider', 'xendit')
                ->lockForUpdate()
                ->first();

            if (! $lockedPayment || ! $lockedPayment->provider_reference) {
                throw new \RuntimeException('Payment Xendit untuk order ini tidak ditemukan.');
            }

            $sessionId = (string) $lockedPayment->provider_reference;
            $verifiedSessionId = (string) data_get($gatewayPayload, 'session_id', '');
            $gatewayData = (array) data_get($gatewayPayload, 'data', []);
            $verificationType = (string) data_get($gatewayPayload, 'verification_type', 'session');
            $status = strtoupper((string) data_get($gatewayData, 'status'));
            $reference = (string) data_get($gatewayData, 'reference_id', '');
            $amount = data_get($gatewayData, $verificationType === 'payment' ? 'request_amount' : 'amount');
            $currency = strtoupper((string) data_get($gatewayData, 'currency', ''));
            $expectedAmount = (int) round((float) $lockedOrder->total_harga);

            $validGatewayPayment = $verificationType === 'payment'
                ? (string) data_get($gatewayPayload, 'payment_id', '') !== ''
                    && (string) data_get($gatewayData, 'payment_id', '') === (string) data_get($gatewayPayload, 'payment_id')
                    && $status === 'SUCCEEDED'
                    && is_array(data_get($gatewayData, 'captures'))
                    && (int) round(array_sum(array_map(
                        fn ($capture) => (float) data_get($capture, 'capture_amount', 0),
                        data_get($gatewayData, 'captures'),
                    ))) === $expectedAmount
                : $verificationType === 'session'
                    && in_array($status, ['COMPLETED', 'PAID', 'SETTLED'], true)
                    && (bool) data_get($gatewayData, 'payment_id');

            if ($verifiedSessionId !== $sessionId
                || ! $validGatewayPayment
                || $reference !== $lockedOrder->kode_order
                || ! is_numeric($amount)
                || (int) round((float) $amount) !== $expectedAmount
                || (int) round((float) $lockedPayment->jumlah) !== $expectedAmount
                || $currency !== 'IDR') {
                throw new \RuntimeException('Data Xendit tidak lolos verifikasi ulang; tidak ada perubahan dilakukan.');
            }

            $items = $lockedOrder->items()->orderBy('ticket_type_id')->get();
            if ($items->isEmpty()) {
                throw new \RuntimeException('Order tidak memiliki item tiket.');
            }

            $requiredByType = $items->groupBy('ticket_type_id')->map(fn ($rows) => (int) $rows->sum('jumlah'));
            $ticketTypes = [];
            foreach ($requiredByType as $ticketTypeId => $required) {
                $ticketType = TicketType::whereKey($ticketTypeId)->lockForUpdate()->first();
                if (! $ticketType) {
                    throw new \RuntimeException('Jenis tiket order tidak ditemukan.');
                }
                if (! $ticketType->hasStock($required)) {
                    throw new \RuntimeException("Kuota tidak mencukupi untuk {$ticketType->nama_tiket}; perlu keputusan operator sebelum pemulihan.");
                }
                $ticketTypes[$ticketTypeId] = [$ticketType, $required];
            }

            foreach ($ticketTypes as [$ticketType, $required]) {
                $ticketType->decrement('sisa_kuota', $required);
                $ticketType->refresh();
                StockLedger::record($ticketType, -$required, StockLedger::RECOVERY, $lockedOrder->kode_order);
            }

            if ($lockedOrder->voucher_id) {
                Voucher::whereKey($lockedOrder->voucher_id)->increment('terpakai');
            }

            $now = now();
            $lockedOrder->update(['status' => OrderStatus::PAID, 'paid_at' => $now]);
            $lockedPayment->update([
                'status' => PaymentStatus::SUCCESS,
                'paid_at' => $now,
                'metode' => 'xendit',
                'payload' => array_merge($lockedPayment->payload ?? [], [
                    'recovery' => [
                        'source' => 'nontix:recover-xendit-order',
                        'payment_id' => data_get($gatewayData, 'payment_id'),
                        'verified_reference_id' => $reference,
                        'verified_amount' => $expectedAmount,
                        'verified_currency' => $currency,
                        'verified_session_id' => $sessionId,
                    ],
                ]),
            ]);

            $this->generateTickets($lockedOrder->fresh());

            return 'recovered';
        });

        if ($result === 'recovered') {
            SendOrderPaidEmail::dispatch($order->id);
        }

        return $result;
    }

    /**
     * Buat tiket + QR per sesi untuk order yang sudah lunas.
     * Idempoten: dilewati bila tiket order sudah pernah dibuat.
     */
    public function generateTickets(Order $order): void
    {
        $order->loadMissing(['items.ticketType.sessions', 'tickets']);

        if ($order->tickets()->exists()) {
            return;
        }

        $holderNames = data_get($order->form_data ?? [], 'ticket_holders', []);
        $holderOffsets = [];

        foreach ($order->items as $item) {
            $ticketType = $item->ticketType;

            if (! $ticketType) {
                continue;
            }

            $sessions = $ticketType->sessions()->orderBy('urutan')->get();
            $sessionIds = $sessions->isEmpty() ? [null] : $sessions->pluck('id')->all();

            for ($i = 0; $i < $item->jumlah; $i++) {
                $holderName = $order->nama_pembeli;
                if ($ticketType->is_addon) {
                    $offset = $holderOffsets[$ticketType->id] ?? 0;
                    $holderName = trim((string) ($holderNames[$ticketType->id][$offset] ?? $holderName));
                    $holderOffsets[$ticketType->id] = $offset + 1;
                }

                $ticket = Ticket::create([
                    'order_id' => $order->id,
                    'order_item_id' => $item->id,
                    'ticket_type_id' => $ticketType->id,
                    'kode_tiket' => $this->uniqueTicketCode(),
                    'nama_pemegang' => $holderName,
                ]);

                foreach ($sessionIds as $sessionId) {
                    TicketPass::create([
                        'ticket_id' => $ticket->id,
                        'event_session_id' => $sessionId,
                        'kode_qr' => $this->uniqueQrCode(),
                    ]);
                }
            }
        }
    }

    /**
     * Batalkan order (manual/kadaluarsa) dan kembalikan kuota + voucher.
     *
     * Idempoten: hanya order berstatus pending yang diproses, sehingga aman
     * dipanggil berkali-kali (tidak menggandakan pengembalian kuota).
     */
    public function cancel(Order $order, OrderStatus $status = OrderStatus::CANCELLED): Order
    {
        if ($order->status !== OrderStatus::PENDING) {
            return $order->fresh($this->relations());
        }

        DB::transaction(function () use ($order, $status) {
            foreach ($order->items as $item) {
                $item->ticketType()->increment('sisa_kuota', $item->jumlah);

                // Ambil ulang dari DB supaya angka yang dicatat sudah final.
                $ticketType = $item->ticketType()->first();

                if ($ticketType) {
                    StockLedger::record(
                        $ticketType,
                        $item->jumlah,
                        StockLedger::RELEASE,
                        $order->kode_order.' | '.$status->value,
                    );
                }
            }

            if ($order->voucher_id) {
                Voucher::where('id', $order->voucher_id)
                    ->where('terpakai', '>', 0)
                    ->decrement('terpakai');
            }

            $order->update(['status' => $status]);
        });

        // Batalkan transaksi di gateway yang dipakai order ini (bila live).
        $this->payments->forOrder($order)?->voidPayment($order);

        return $order->fresh($this->relations());
    }

    /**
     * Batalkan semua order pending yang melewati batas bayar + masa tenggang.
     *
     * Masa tenggang (nontix.expiry_grace_minutes) mencegah order dibatalkan
     * tepat saat pembeli menyelesaikan bayar di detik-detik terakhir, sementara
     * webhook gateway baru sampai setelahnya (uang masuk tapi tiket tak terbit).
     */
    public function expireOverdue(): int
    {
        $grace = max(0, (int) config('nontix.expiry_grace_minutes'));

        $count = 0;

        Order::expired($grace)->with('items')->chunkById(100, function ($orders) use (&$count) {
            foreach ($orders as $order) {
                $this->cancel($order, OrderStatus::EXPIRED);
                $count++;
            }
        });

        return $count;
    }

    /**
     * Jumlah addon yang masih boleh dibeli untuk satu pesanan utama.
     * Batas mengikuti tiket utama yang masih berlaku, max_per_order addon,
     * serta addon serupa yang sudah dibeli pada checkout atau order addon lain.
     */
    public function maxAddonQuantityForOrder(Order $induk, TicketType $addon): int
    {
        if (! $induk->isPaid() || (float) $induk->total_harga <= 0 || $induk->isAddon() || ! $addon->is_addon
            || (int) $induk->event_id !== (int) $addon->event_id
            || $addon->status !== 'aktif'
            || ! $addon->addon_for_ticket_type_id) {
            return 0;
        }

        $parent = TicketType::query()
            ->where('event_id', $induk->event_id)
            ->where('is_addon', false)
            ->where('status', 'aktif')
            ->find($addon->addon_for_ticket_type_id);

        if (! $parent) {
            return 0;
        }

        $eligibleMainTickets = $induk->tickets()
            ->where('ticket_type_id', $parent->id)
            ->whereHas('passes', fn ($passes) => $passes->whereNull('cancelled_at'))
            ->count();

        if ($eligibleMainTickets < 1) {
            return 0;
        }

        $usedInMainOrder = (int) $induk->items()
            ->where('ticket_type_id', $addon->id)
            ->sum('jumlah');

        $usedInAddonOrders = (int) $induk->addonOrders()
            ->whereIn('status', [OrderStatus::PENDING->value, OrderStatus::PAID->value])
            ->with(['items' => fn ($items) => $items->where('ticket_type_id', $addon->id)])
            ->get()
            ->sum(fn (Order $child) => $child->items->sum('jumlah'));

        $maxPerTiketUtama = $addon->max_per_order === null
            ? 1
            : max(0, (int) $addon->max_per_order);
        $remainingCapacity = max(0, ($eligibleMainTickets * $maxPerTiketUtama) - $usedInMainOrder - $usedInAddonOrders);

        return $remainingCapacity;
    }

    /**
     * Buat order addon terpisah dengan status pending. Pembayaran wajib melalui
     * PaymentManager; tiket hanya diterbitkan setelah markPaid dari callback.
     * Reservasi kuota dilepas jika pembayaran gagal/kedaluwarsa.
     *
     * @param  array{nama:string, email:?string, whatsapp:?string, ticket_holders:array<int, string>}  $buyer
     */
    public function createAddon(Order $induk, TicketType $addon, array $buyer, int $jumlah = 1): Order
    {
        if ($jumlah < 1) {
            throw ValidationException::withMessages(['jumlah' => 'Jumlah addon tidak valid.']);
        }

        $holderNames = array_values(array_map(
            static fn ($name) => is_string($name) ? trim($name) : '',
            $buyer['ticket_holders'] ?? [],
        ));
        if (count($holderNames) !== $jumlah || in_array('', $holderNames, true)) {
            throw ValidationException::withMessages([
                'ticket_holders' => 'Isi nama untuk setiap peserta tambahan.',
            ]);
        }
        $buyer['ticket_holders'] = $holderNames;

        return DB::transaction(function () use ($induk, $addon, $buyer, $jumlah) {
            $induk = Order::query()->whereKey($induk->id)->lockForUpdate()->firstOrFail();
            $addon = TicketType::query()->whereKey($addon->id)->lockForUpdate()->firstOrFail();
            if ($addon->addon_for_ticket_type_id) {
                TicketType::query()->whereKey($addon->addon_for_ticket_type_id)->lockForUpdate()->first();
            }

            $maksimum = $this->maxAddonQuantityForOrder($induk, $addon);
            if ($maksimum < 1 || $jumlah > $maksimum) {
                throw ValidationException::withMessages([
                    'jumlah' => $maksimum < 1
                        ? 'Addon tidak tersedia untuk tiket utama pada pesanan ini.'
                        : "Jumlah addon melebihi batas yang masih tersedia ({$maksimum}).",
                ]);
            }

            if (! $addon->hasStock($jumlah)) {
                throw ValidationException::withMessages([
                    'jumlah' => "Sisa kuota {$addon->nama_tiket} tidak mencukupi (tersisa {$addon->sisa_kuota}).",
                ]);
            }

            $total = (float) $addon->harga * $jumlah;
            $order = Order::create([
                'event_id' => $induk->event_id,
                'addon_dari_order_id' => $induk->id,
                'nama_pembeli' => $buyer['nama'],
                'email' => $buyer['email'] ?? $induk->email,
                'whatsapp' => $buyer['whatsapp'] ?? $induk->whatsapp,
                'form_data' => ['ticket_holders' => [$addon->id => $buyer['ticket_holders']]],
                'subtotal' => $total,
                'diskon' => 0,
                'total_harga' => $total,
                'biaya_layanan' => (float) config('nontix.service_fee') * $jumlah,
                'status' => OrderStatus::PENDING,
                'batas_bayar' => now()->addMinutes((int) config('nontix.order_expiry_minutes')),
                'sumber' => Order::SUMBER_ONLINE,
            ]);

            $order->items()->create([
                'ticket_type_id' => $addon->id,
                'jumlah' => $jumlah,
                'harga_satuan' => $addon->harga,
                'subtotal' => $total,
            ]);

            $addon->decrement('sisa_kuota', $jumlah);
            $addon->refresh();
            StockLedger::record($addon, -$jumlah, StockLedger::RESERVE, $order->kode_order);

            return $order->fresh($this->relations());
        }, 3);
    }

    public function relations(): array
    {
        return [
            'event.sessions',
            'items.ticketType.sessions',
            'tickets.ticketType',
            'tickets.passes.session',
            'voucher',
            'payments',
        ];
    }

    private function uniqueTicketCode(): string
    {
        do {
            $code = Code::ticket();
        } while (Ticket::where('kode_tiket', $code)->exists());

        return $code;
    }

    private function uniqueQrCode(): string
    {
        do {
            $code = Code::qr();
        } while (TicketPass::where('kode_qr', $code)->exists());

        return $code;
    }
}
