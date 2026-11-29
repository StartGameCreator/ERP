<?php

use App\Modules\Payments\Http\Controllers\ChargeController;
use App\Modules\Payments\Http\Controllers\PaymentAccountController;
use App\Modules\Payments\Http\Controllers\TerminalController;
use App\Modules\Payments\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

// HUB de pagamentos (Fase 10A).
// Aviso do provedor: público (sem login), limitado por taxa; só guarda e enfileira.
Route::post('webhooks/payments/{provider}/{account}', WebhookController::class)->middleware('throttle:240,1');

Route::middleware('auth:sanctum')->prefix('payments')->group(function () {
    // Conta de recebimento: a empresa (financeiro) ou o revendedor/plataforma (cobrança das faturas).
    $manageAccount = 'permission:finance.manage,billing.manage';
    Route::get('account', [PaymentAccountController::class, 'show'])->middleware($manageAccount);
    Route::put('account', [PaymentAccountController::class, 'update'])->middleware($manageAccount);
    Route::post('account/check', [PaymentAccountController::class, 'check'])->middleware($manageAccount);

    // Maquininhas Point da empresa (10B).
    Route::middleware(['tenant', 'module:pagamentos', 'permission:finance.manage'])->group(function () {
        Route::get('terminals', [TerminalController::class, 'index']);
        Route::post('terminals', [TerminalController::class, 'store']);
        Route::patch('terminals/{id}', [TerminalController::class, 'update'])->whereUuid('id');
    });

    Route::get('charges', [ChargeController::class, 'index'])->middleware('permission:finance.view,billing.view,billing.manage');
    Route::post('charges/title', [ChargeController::class, 'forTitle'])->middleware(['tenant', 'module:financeiro', 'module:pagamentos', 'permission:finance.manage']);
    Route::post('charges/invoice', [ChargeController::class, 'forInvoice'])->middleware('permission:billing.manage');
    Route::post('charges/{id}/refresh', [ChargeController::class, 'refresh'])->whereUuid('id')->middleware('permission:finance.manage,billing.manage');
    Route::post('charges/{id}/cancel', [ChargeController::class, 'cancel'])->whereUuid('id')->middleware('permission:finance.manage,billing.manage');
});
