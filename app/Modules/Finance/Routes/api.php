<?php
// RelianceBackend/app/Modules/Finance/Routes/api.php

use Illuminate\Support\Facades\Route;
use App\Modules\Finance\Controllers\WalletController;
use App\Modules\Finance\Controllers\PaymentController;
use App\Modules\Finance\Controllers\HoldController;
use App\Modules\Finance\Controllers\PlatformFeeController;
use App\Modules\Finance\Controllers\CreditController;
use App\Modules\Finance\Controllers\WebhookController;
use App\Modules\Finance\Controllers\AdminFinanceController;
use App\Modules\Finance\Controllers\AdminPayoutController;

// ── Public Webhook Routes (no auth, verified by signature) ──
Route::post('webhooks/notchpay', [WebhookController::class, 'notchpay']);
Route::post('webhooks/fapshi', [WebhookController::class, 'fapshi']);

Route::middleware(['auth:sanctum'])->group(function () {

    // ── Wallet ──────────────────────────────────────────────
    // Frais de diagnostic
    Route::post('requests/{id}/diagnostic', [\App\Modules\Finance\Controllers\DiagnosticController::class, 'store']);
    Route::get('requests/{id}/diagnostic', [\App\Modules\Finance\Controllers\DiagnosticController::class, 'show']);
    Route::post('diagnostics/{id}/pay', [\App\Modules\Finance\Controllers\DiagnosticController::class, 'pay'])->middleware('2fa.clients');

    Route::get('wallet', [WalletController::class, 'show']);
    Route::post('wallet/recharge', [WalletController::class, 'recharge'])->middleware('2fa.clients');
    Route::get('wallet/transactions', [WalletController::class, 'transactions']);
    Route::post('wallet/withdraw', [WalletController::class, 'withdraw'])->middleware('2fa.clients');

    // ── Payments ────────────────────────────────────────────
    Route::get('payments', [PaymentController::class, 'index']);
    Route::get('payments/{id}', [PaymentController::class, 'show']);
    Route::post('payments/{id}/confirm', [PaymentController::class, 'confirm']);

    // ── Holds (Escrow) ──────────────────────────────────────
    Route::get('holds', [HoldController::class, 'index']);
    Route::post('holds', [HoldController::class, 'store']);
    Route::post('holds/{id}/capture', [HoldController::class, 'capture']);
    Route::post('holds/{id}/release', [HoldController::class, 'release']);

    // ── Credits & Exchange Rates ────────────────────────────
    Route::get('credits/rates', [CreditController::class, 'rates']);
    Route::post('credits/purchase', [CreditController::class, 'purchase'])->middleware('2fa.clients');

    // ── Admin Finance Routes ────────────────────────────────
    Route::middleware('role:admin')->group(function () {
        // Supervision des comptes et des mouvements de fonds
        Route::get('admin/finance/summary', [AdminFinanceController::class, 'summary']);
        Route::get('admin/finance/accounts', [AdminFinanceController::class, 'accounts']);
        Route::get('admin/finance/movements', [AdminFinanceController::class, 'movements']);
        Route::get('admin/finance/holds', [AdminFinanceController::class, 'holds']);
        Route::post('admin/finance/accounts/{id}/credit', [AdminFinanceController::class, 'credit'])->whereUuid('id');

        // Platform Fees Admin
        Route::get('admin/revenue', [\App\Modules\Finance\Controllers\AdminRevenueController::class, 'index']);
        Route::get('admin/fees', [PlatformFeeController::class, 'index']);
        Route::post('admin/fees', [PlatformFeeController::class, 'store']);
        Route::put('admin/fees/{id}', [PlatformFeeController::class, 'update']);
        Route::patch('admin/fees/{id}/toggle', [PlatformFeeController::class, 'toggle']);

        // Exchange Rates Admin
        Route::get('admin/credits/rates', [CreditController::class, 'adminRates']);
        Route::post('admin/credits/rates', [CreditController::class, 'setRate']);

        // Payout Admin (withdrawal approval workflow)
        Route::get('admin/payouts', [AdminPayoutController::class, 'all']);
        Route::get('admin/payouts/pending', [AdminPayoutController::class, 'pending']);
        Route::get('admin/payouts/stats', [AdminPayoutController::class, 'stats']);
        Route::post('admin/payouts/{id}/approve', [AdminPayoutController::class, 'approve']);
        Route::post('admin/payouts/{id}/reject', [AdminPayoutController::class, 'reject']);
    });
});
