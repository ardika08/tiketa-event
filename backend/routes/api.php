<?php

use App\Http\Controllers\Api\Admin\AdminController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\Partner\EventController as PartnerEventController;
use App\Http\Controllers\Api\Partner\FormFieldController;
use App\Http\Controllers\Api\Partner\GateController;
use App\Http\Controllers\Api\Partner\ManualOrderController;
use App\Http\Controllers\Api\Partner\OrderController as PartnerOrderController;
use App\Http\Controllers\Api\Partner\PayoutController;
use App\Http\Controllers\Api\Partner\ProfileController;
use App\Http\Controllers\Api\Partner\ReportController as PartnerReportController;
use App\Http\Controllers\Api\Partner\ScanController;
use App\Http\Controllers\Api\Partner\SeatPlanController;
use App\Http\Controllers\Api\Partner\StaffController;
use App\Http\Controllers\Api\Partner\StaffPortalController;
use App\Http\Controllers\Api\Partner\TicketTypeController;
use App\Http\Controllers\Api\Partner\UploadController;
use App\Http\Controllers\Api\Partner\VoucherController as PartnerVoucherController;
use App\Http\Controllers\Api\Public\AddonOrderController as PublicAddonController;
use App\Http\Controllers\Api\Public\EventController as PublicEventController;
use App\Http\Controllers\Api\Public\OrderController as PublicOrderController;
use App\Http\Controllers\Api\Public\PaymentController as PublicPaymentController;
use App\Http\Controllers\Api\Public\TicketController as PublicTicketController;
use App\Http\Controllers\Api\Public\VoucherController as PublicVoucherController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Autentikasi
|--------------------------------------------------------------------------
*/
Route::post('/auth/partner/register', [AuthController::class, 'registerPartner']);
Route::post('/auth/login', [AuthController::class, 'login']);

/*
|--------------------------------------------------------------------------
| Publik (tanpa login)
|--------------------------------------------------------------------------
*/
Route::get('/events', [PublicEventController::class, 'index']);
Route::get('/events/{slug}', [PublicEventController::class, 'show']);
// Link checkout langsung per tiket — satu tiket, tanpa daftar tiket lain.
Route::get('/events/{slug}/tiket/{ticketSlug}', [PublicEventController::class, 'tiket']);
Route::post('/vouchers/validate', [PublicVoucherController::class, 'validate']);

Route::post('/orders', [PublicOrderController::class, 'store']);
Route::get('/orders/{kodeOrder}', [PublicOrderController::class, 'show']);

// Addon: wajib kode pesanan induk yang lunas, jadi tidak bisa dipakai untuk
// membeli tiket murah tanpa pernah membeli tiket utama.
// Throttle karena kode pesanan bisa ditebak dan endpoint ini membuka data
// pembeli (nama + email tersamar).
Route::post('/addons/validate', [PublicAddonController::class, 'validateCode'])
    ->middleware('throttle:10,10');
Route::post('/addons', [PublicAddonController::class, 'store'])
    ->middleware('throttle:10,10');

Route::get('/tickets', [PublicTicketController::class, 'show']);
// Rate limit: endpoint publik ini mengirim e-mail ke alamat pembeli, jadi
// tanpa batas ia bisa dipakai untuk membanjiri inbox seseorang (email bombing).
// 3 percobaan / 10 menit per IP — cukup untuk pembeli yang salah ketik.
Route::post('/tickets/resend', [PublicTicketController::class, 'resend'])
    ->middleware('throttle:3,10');

Route::get('/payments/gateways', [PublicPaymentController::class, 'gateways']);
Route::post('/payments/callback', [PublicPaymentController::class, 'callback']);
Route::get('/payments/{kodeOrder}/status', [PublicPaymentController::class, 'status']);
Route::get('/payments/{kodeOrder}/sync', [PublicPaymentController::class, 'sync']);
Route::get('/payments/{kodeOrder}/fake', [PublicPaymentController::class, 'fake']);

/*
|--------------------------------------------------------------------------
| Terautentikasi
|--------------------------------------------------------------------------
*/
// 'sesi.idle' mencabut token yang menganggur terlalu lama (lihat
// App\Http\Middleware\EnsureSessionIdle + config/nontix.php 'session').
Route::middleware(['auth:sanctum', 'sesi.idle'])->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    /*
    |----------------------------------------------------------------------
    | Partner
    |----------------------------------------------------------------------
    */
    Route::middleware('role:partner')->prefix('partner')->group(function () {
        Route::get('/events', [PartnerEventController::class, 'index']);
        Route::post('/events', [PartnerEventController::class, 'store']);
        Route::get('/events/{event}', [PartnerEventController::class, 'show']);
        Route::put('/events/{event}', [PartnerEventController::class, 'update']);
        Route::delete('/events/{event}', [PartnerEventController::class, 'destroy']);
        Route::post('/events/{event}/sessions', [PartnerEventController::class, 'storeSession']);
        Route::put('/events/{event}/sessions/{session}', [PartnerEventController::class, 'updateSession']);
        Route::delete('/events/{event}/sessions/{session}', [PartnerEventController::class, 'destroySession']);

        Route::get('/ticket-types', [TicketTypeController::class, 'index']);
        Route::post('/ticket-types', [TicketTypeController::class, 'store']);
        Route::get('/ticket-types/{ticketType}', [TicketTypeController::class, 'show']);
        Route::put('/ticket-types/{ticketType}', [TicketTypeController::class, 'update']);
        Route::delete('/ticket-types/{ticketType}', [TicketTypeController::class, 'destroy']);
        Route::put('/ticket-types/{ticketType}/sessions', [TicketTypeController::class, 'syncSessions']);

        Route::get('/vouchers', [PartnerVoucherController::class, 'index']);
        Route::post('/vouchers', [PartnerVoucherController::class, 'store']);
        Route::put('/vouchers/{voucher}', [PartnerVoucherController::class, 'update']);
        Route::delete('/vouchers/{voucher}', [PartnerVoucherController::class, 'destroy']);

        Route::get('/gates', [GateController::class, 'index']);
        Route::post('/gates', [GateController::class, 'store']);
        Route::put('/gates/{gate}', [GateController::class, 'update']);
        Route::delete('/gates/{gate}', [GateController::class, 'destroy']);

        Route::get('/staffs', [StaffController::class, 'index']);
        Route::get('/staff-session-options', [StaffController::class, 'sessionOptions']);
        Route::post('/staffs', [StaffController::class, 'store']);
        Route::put('/staffs/{staff}', [StaffController::class, 'update']);
        Route::delete('/staffs/{staff}', [StaffController::class, 'destroy']);

        Route::get('/form-fields', [FormFieldController::class, 'index']);
        Route::post('/form-fields', [FormFieldController::class, 'store']);
        Route::put('/form-fields/{formField}', [FormFieldController::class, 'update']);
        Route::delete('/form-fields/{formField}', [FormFieldController::class, 'destroy']);

        Route::get('/events/{event}/seat-plan', [SeatPlanController::class, 'show']);
        Route::put('/events/{event}/seat-plan', [SeatPlanController::class, 'upsert']);

        Route::get('/profile', [ProfileController::class, 'show']);
        Route::put('/profile', [ProfileController::class, 'update']);
        Route::put('/profile/legal', [ProfileController::class, 'updateLegal']);

        Route::get('/analytics', [PartnerReportController::class, 'analytics']);
        Route::get('/buyers', [PartnerReportController::class, 'buyers']);
        // Berkas biner, bukan JSON — endpoint terpisah agar kontraknya jelas.
        Route::get('/buyers/pdf', [PartnerReportController::class, 'buyersPdf']);
        Route::prefix('/ticket-cancellations/{event}')->controller(\App\Http\Controllers\Api\Partner\TicketCancellationController::class)->group(function () {
            Route::get('/', 'index')->middleware('throttle:60,1');
            Route::post('/', 'store')->middleware('throttle:15,1');
            Route::post('/retry/{notification}', 'retry')->whereNumber('notification')->middleware('throttle:15,1');
        });
        // Kirim ulang e-ticket oleh partner (tombol di /partner/pembeli).
        // Dibatasi 20x / 10 menit: cukup untuk membantu beberapa pembeli
        // sekaligus, tetapi mencegah klik berulang yang tak sengaja.
        Route::post('/orders/{order}/resend', [PartnerOrderController::class, 'resendTicket'])
            ->middleware('throttle:20,10');
        // Riwayat email sebuah pesanan + jalur darurat "kirim ke email lain"
        // (kasus email pembeli diblokir diam-diam, mis. @outlook.com).
        Route::get('/orders/{order}/emails', [PartnerOrderController::class, 'riwayatEmail']);
        Route::post('/orders/{order}/email-alternatif', [PartnerOrderController::class, 'kirimKeEmailAlternatif'])
            ->middleware('throttle:10,10');
        // Penjualan manual (OTS/tunai/transfer): langsung lunas + QR + email.
        Route::post('/manual-orders', [ManualOrderController::class, 'store'])
            ->middleware('throttle:60,10');
        Route::get('/finance', [PartnerReportController::class, 'finance']);
        Route::get('/finance/pdf', [PartnerReportController::class, 'financePdf']);
        Route::get('/sales', [PartnerReportController::class, 'sales']);

        Route::get('/payouts', [PayoutController::class, 'index']);
        Route::post('/payouts', [PayoutController::class, 'store']);
        Route::delete('/payouts/{payout}', [PayoutController::class, 'destroy']);

        Route::post('/uploads', [UploadController::class, 'store']);

        Route::get('/scan/sessions/{event}', [ScanController::class, 'sessions']);
        Route::put('/scan/sessions/{event}/jadwal', [ScanController::class, 'updateSchedule']);
        Route::post('/scan', [ScanController::class, 'scan']);
        Route::get('/attendance', [ScanController::class, 'attendance']);
    });

    /*
    |----------------------------------------------------------------------
    | Staff (check-in di pintu masuk)
    |----------------------------------------------------------------------
    */
    Route::middleware('role:staff')->prefix('staff')->group(function () {
        Route::get('/events', [StaffPortalController::class, 'events']);
        Route::get('/dashboard', [StaffPortalController::class, 'dashboard']);
        Route::get('/profile', [StaffPortalController::class, 'profile']);
        Route::get('/history', [StaffPortalController::class, 'attendance']);
    });

    Route::middleware('role:staff,partner')->prefix('staff')->group(function () {
        Route::get('/scan/sessions/{event}', [ScanController::class, 'sessions']);
        Route::post('/scan', [ScanController::class, 'scan']);
    });

    /*
    |----------------------------------------------------------------------
    | Admin Platform
    |----------------------------------------------------------------------
    */
    Route::middleware('role:admin_platform')->prefix('admin')->group(function () {
        Route::get('/dashboard', [AdminController::class, 'dashboard']);
        Route::get('/partners', [AdminController::class, 'partners']);
        Route::get('/partners/{organizer}', [AdminController::class, 'partner']);
        Route::put('/partners/{organizer}', [AdminController::class, 'updatePartner']);
        Route::get('/events', [AdminController::class, 'events']);
        Route::get('/revenue', [AdminController::class, 'revenue']);
        Route::get('/reports', [AdminController::class, 'reports']);
        Route::get('/payouts', [AdminController::class, 'payouts']);
        Route::put('/payouts/{payout}', [AdminController::class, 'updatePayout']);
        Route::post('/uploads', [AdminController::class, 'upload']);
        Route::get('/mayar/webhook', [AdminController::class, 'mayarWebhookInfo']);
        Route::post('/mayar/webhook', [AdminController::class, 'registerMayarWebhook']);

        Route::get('/payment-settings', [AdminController::class, 'paymentSettings']);
        Route::put('/payment-settings', [AdminController::class, 'updatePaymentSettings']);
    });
});
