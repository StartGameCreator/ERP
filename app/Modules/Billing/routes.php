<?php

use App\Modules\Billing\Http\Controllers\InvoiceController;
use App\Modules\Billing\Http\Controllers\MyBillingController;
use App\Modules\Billing\Http\Controllers\PlanController;
use App\Modules\Billing\Http\Controllers\SubscriptionController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->prefix('billing')->group(function () {
    // Cliente: a própria assinatura e faturas.
    Route::get('my', MyBillingController::class)->middleware('permission:billing.view');

    // Vendedor (plataforma → revendedores; revendedor → empresas).
    Route::middleware('permission:billing.manage')->group(function () {
        Route::get('modules', [PlanController::class, 'modules']);
        Route::get('plans', [PlanController::class, 'index']);
        Route::post('plans', [PlanController::class, 'store']);
        Route::put('plans/{id}', [PlanController::class, 'update'])->whereUuid('id');

        Route::get('subscriptions', [SubscriptionController::class, 'index']);
        Route::post('subscriptions', [SubscriptionController::class, 'store']);
        Route::patch('subscriptions/{id}', [SubscriptionController::class, 'update'])->whereUuid('id');
        Route::post('subscriptions/{id}/cancel', [SubscriptionController::class, 'cancel'])->whereUuid('id');

        Route::get('invoices', [InvoiceController::class, 'index']);
        Route::post('invoices/{id}/pay', [InvoiceController::class, 'pay'])->whereUuid('id');
        Route::post('invoices/{id}/void', [InvoiceController::class, 'void'])->whereUuid('id');
    });
});
