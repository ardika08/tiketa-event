<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Gateways\XenditService;
use App\Services\OrderService;
use Illuminate\Console\Command;
use RuntimeException;

class RecoverExpiredXenditOrder extends Command
{
    protected $signature = 'nontix:recover-xendit-order {kode_order} {--payment-id= : Verify a specific Xendit payment ID instead of the checkout session} {--apply : Apply recovery after server-side Xendit verification}';

    protected $description = 'Verify Xendit and safely recover one expired paid order (dry-run by default)';

    public function handle(XenditService $xendit, OrderService $orders): int
    {
        $kode = (string) $this->argument('kode_order');
        $order = Order::where('kode_order', $kode)->first();

        if (! $order) {
            $this->error('Order tidak ditemukan. Tidak ada perubahan dilakukan.');

            return self::FAILURE;
        }

        if ($order->status === OrderStatus::PAID) {
            $this->info("Order {$kode} sudah lunas; tidak ada perubahan dilakukan.");

            return self::SUCCESS;
        }

        if ($order->status !== OrderStatus::EXPIRED) {
            $this->error("Status order {$kode} bukan kadaluarsa. Perintah ini hanya untuk order kadaluarsa.");

            return self::FAILURE;
        }

        $payment = $order->payments()->where('provider', 'xendit')->latest()->first();
        if (! $payment) {
            $this->error('Payment Xendit untuk order ini tidak ditemukan. Tidak ada perubahan dilakukan.');

            return self::FAILURE;
        }

        $paymentId = trim((string) $this->option('payment-id'));
        $verification = $paymentId !== ''
            ? $xendit->verifiedPaidPayment($order, $paymentId)
            : $xendit->verifiedPaidSession($order);
        if (! $verification) {
            $this->error('Verifikasi Xendit gagal (status, ID, reference, nominal, mata uang, atau capture). Tidak ada perubahan dilakukan.');

            return self::FAILURE;
        }

        $this->line("Order: {$kode}");
        $this->line($paymentId !== ''
            ? 'Verifikasi Xendit Payment: sukses; status, reference, nominal, capture, dan IDR cocok.'
            : 'Verifikasi Xendit Session: sukses; reference, nominal, dan IDR cocok.');

        if (! $this->option('apply')) {
            $this->warn('Dry-run valid; database, kuota, tiket, dan email belum diubah. Ulangi dengan --apply untuk meneruskan.');

            return self::SUCCESS;
        }

        try {
            $result = $orders->recoverExpiredPaid($order, $payment, $verification);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($result === 'already_paid') {
            $this->info("Order {$kode} sudah lunas; tidak ada perubahan tambahan.");

            return self::SUCCESS;
        }

        $this->info("Pemulihan selesai untuk {$kode}: status lunas, tiket diterbitkan, dan email e-tiket dimasukkan ke antrean.");

        return self::SUCCESS;
    }
}
