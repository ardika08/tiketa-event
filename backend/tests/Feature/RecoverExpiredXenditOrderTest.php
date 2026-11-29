<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Jobs\SendOrderPaidEmail;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\InteractsWithNontix;
use Tests\TestCase;

class RecoverExpiredXenditOrderTest extends TestCase
{
    use InteractsWithNontix, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('nontix.xendit.mode', 'test');
        config()->set('nontix.xendit.secret_key', 'xnd_development_test');
    }

    public function test_dry_run_verifies_xendit_without_changing_expired_order(): void
    {
        [$order, $ticketType] = $this->expiredOrder();
        $this->fakeCompletedSession($order);

        $this->artisan('nontix:recover-xendit-order', ['kode_order' => $order->kode_order])
            ->expectsOutputToContain('Dry-run valid');

        $this->assertSame(OrderStatus::EXPIRED, $order->fresh()->status);
        $this->assertSame(10, $ticketType->fresh()->sisa_kuota);
        $this->assertSame(PaymentStatus::PENDING, $order->payments()->first()->fresh()->status);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_dry_run_verifies_an_explicit_succeeded_payment_id_when_session_is_expired(): void
    {
        [$order, $ticketType] = $this->expiredOrder();
        $paymentId = 'py-00000000-0000-0000-0000-000000000001';
        $this->fakeSucceededPayment($order, $paymentId);

        $this->artisan('nontix:recover-xendit-order', [
            'kode_order' => $order->kode_order,
            '--payment-id' => $paymentId,
        ])->expectsOutputToContain('Dry-run valid');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v3/payments/'.$paymentId)
            && $request->hasHeader('api-version', '2024-11-11'));
        $this->assertSame(OrderStatus::EXPIRED, $order->fresh()->status);
        $this->assertSame(10, $ticketType->fresh()->sisa_kuota);
        $this->assertSame(PaymentStatus::PENDING, $order->payments()->first()->fresh()->status);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_apply_recovers_order_from_a_verified_explicit_payment_id(): void
    {
        Queue::fake();
        [$order, $ticketType] = $this->expiredOrder();
        $paymentId = 'py-00000000-0000-0000-0000-000000000001';
        $this->fakeSucceededPayment($order, $paymentId);

        $this->artisan('nontix:recover-xendit-order', [
            'kode_order' => $order->kode_order,
            '--payment-id' => $paymentId,
            '--apply' => true,
        ])->expectsOutputToContain('Pemulihan selesai');

        $this->assertSame(OrderStatus::PAID, $order->fresh()->status);
        $this->assertSame(PaymentStatus::SUCCESS, $order->payments()->first()->fresh()->status);
        $this->assertSame(9, $ticketType->fresh()->sisa_kuota);
        $this->assertDatabaseCount('tickets', 1);
        $this->assertSame($paymentId, data_get($order->payments()->first()->fresh()->payload, 'recovery.payment_id'));
        Queue::assertPushed(SendOrderPaidEmail::class, 1);
    }

    public function test_explicit_payment_id_requires_a_full_succeeded_capture(): void
    {
        [$order, $ticketType] = $this->expiredOrder();
        $paymentId = 'py-00000000-0000-0000-0000-000000000001';
        $this->fakeSucceededPayment($order, $paymentId, [
            'captures' => [['capture_amount' => 99999]],
        ]);

        $this->artisan('nontix:recover-xendit-order', [
            'kode_order' => $order->kode_order,
            '--payment-id' => $paymentId,
            '--apply' => true,
        ])->expectsOutputToContain('Verifikasi Xendit gagal');

        $this->assertSame(OrderStatus::EXPIRED, $order->fresh()->status);
        $this->assertSame(10, $ticketType->fresh()->sisa_kuota);
        $this->assertSame(PaymentStatus::PENDING, $order->payments()->first()->fresh()->status);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_explicit_payment_id_mismatch_aborts_recovery_without_side_effects(): void
    {
        [$order, $ticketType] = $this->expiredOrder();
        $paymentId = 'py-00000000-0000-0000-0000-000000000001';
        $this->fakeSucceededPayment($order, $paymentId, ['reference_id' => 'NTX-OTHER']);

        $this->artisan('nontix:recover-xendit-order', [
            'kode_order' => $order->kode_order,
            '--payment-id' => $paymentId,
            '--apply' => true,
        ])->expectsOutputToContain('Verifikasi Xendit gagal');

        $this->assertSame(OrderStatus::EXPIRED, $order->fresh()->status);
        $this->assertSame(10, $ticketType->fresh()->sisa_kuota);
        $this->assertSame(PaymentStatus::PENDING, $order->payments()->first()->fresh()->status);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_apply_recovers_verified_expired_order_once_and_queues_ticket_email(): void
    {
        Queue::fake();
        [$order, $ticketType] = $this->expiredOrder();
        $this->fakeCompletedSession($order);

        $this->artisan('nontix:recover-xendit-order', [
            'kode_order' => $order->kode_order,
            '--apply' => true,
        ])->expectsOutputToContain('Pemulihan selesai');

        $this->assertSame(OrderStatus::PAID, $order->fresh()->status);
        $this->assertSame(PaymentStatus::SUCCESS, $order->payments()->first()->fresh()->status);
        $this->assertSame(9, $ticketType->fresh()->sisa_kuota);
        $this->assertDatabaseCount('tickets', 1);
        Queue::assertPushed(SendOrderPaidEmail::class, 1);

        $this->artisan('nontix:recover-xendit-order', [
            'kode_order' => $order->kode_order,
            '--apply' => true,
        ])->expectsOutputToContain('sudah lunas');

        $this->assertDatabaseCount('tickets', 1);
        Queue::assertPushed(SendOrderPaidEmail::class, 1);
    }

    public function test_recovery_aborts_when_xendit_reference_or_amount_does_not_match(): void
    {
        [$order, $ticketType] = $this->expiredOrder();
        Http::fake([
            'api.xendit.co/sessions/ps-recovery' => Http::response([
                'status' => 'COMPLETED',
                'payment_id' => 'pay-1',
                'reference_id' => 'ANOTHER-ORDER',
                'amount' => 99999,
                'currency' => 'IDR',
            ]),
        ]);

        $this->artisan('nontix:recover-xendit-order', [
            'kode_order' => $order->kode_order,
            '--apply' => true,
        ])->expectsOutputToContain('Verifikasi Xendit gagal');

        $this->assertSame(OrderStatus::EXPIRED, $order->fresh()->status);
        $this->assertSame(10, $ticketType->fresh()->sisa_kuota);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_recovery_aborts_if_released_quota_has_been_sold(): void
    {
        [$order, $ticketType] = $this->expiredOrder();
        $ticketType->update(['sisa_kuota' => 0]);
        $this->fakeCompletedSession($order);

        $this->artisan('nontix:recover-xendit-order', [
            'kode_order' => $order->kode_order,
            '--apply' => true,
        ])->expectsOutputToContain('Kuota tidak mencukupi');

        $this->assertSame(OrderStatus::EXPIRED, $order->fresh()->status);
        $this->assertSame(0, $ticketType->fresh()->sisa_kuota);
        $this->assertDatabaseCount('tickets', 0);
    }

    private function expiredOrder(): array
    {
        [, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);
        $ticketType = $this->createTicketType($event, ['harga' => 100000, 'kuota' => 10, 'sisa_kuota' => 10]);

        $order = Order::create([
            'event_id' => $event->id,
            'kode_order' => 'NTX-RECOV1',
            'nama_pembeli' => 'Pembeli Test',
            'email' => 'buyer@example.test',
            'whatsapp' => '08123456789',
            'subtotal' => 100000,
            'diskon' => 0,
            'total_harga' => 100000,
            'status' => OrderStatus::EXPIRED,
            'batas_bayar' => now()->subHour(),
        ]);

        $order->items()->create([
            'ticket_type_id' => $ticketType->id,
            'jumlah' => 1,
            'harga_satuan' => 100000,
            'subtotal' => 100000,
        ]);
        $order->payments()->create([
            'provider' => 'xendit',
            'provider_reference' => 'ps-recovery',
            'jumlah' => 100000,
            'status' => PaymentStatus::PENDING,
        ]);

        return [$order, $ticketType];
    }

    private function fakeCompletedSession(Order $order): void
    {
        Http::fake([
            'api.xendit.co/sessions/ps-recovery' => Http::response([
                'status' => 'COMPLETED',
                'payment_id' => 'pay-verified',
                'reference_id' => $order->kode_order,
                'amount' => 100000,
                'currency' => 'IDR',
            ]),
        ]);
    }

    private function fakeSucceededPayment(Order $order, string $paymentId, array $overrides = []): void
    {
        Http::fake([
            'api.xendit.co/v3/payments/'.$paymentId => Http::response(array_merge([
                'payment_id' => $paymentId,
                'status' => 'SUCCEEDED',
                'reference_id' => $order->kode_order,
                'request_amount' => 100000,
                'currency' => 'IDR',
                'captures' => [['capture_amount' => 100000]],
            ], $overrides)),
        ]);
    }
}
