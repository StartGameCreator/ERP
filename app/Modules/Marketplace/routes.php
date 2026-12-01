<?php

use App\Modules\Marketplace\Http\Controllers\DocumentFileController;
use App\Modules\Marketplace\Http\Controllers\IntegrationController;
use App\Modules\Marketplace\Http\Controllers\ProvisionController;
use App\Modules\Marketplace\Http\Middleware\EnsureMarketplaceToken;
use App\Modules\Marketplace\Http\Middleware\VerifyProvisionKey;
use Illuminate\Support\Facades\Route;

// Integração com o marketplace.
Route::prefix('marketplace')->group(function () {
    // Servidor do marketplace → ERP: cria/reconecta a empresa de uma loja.
    Route::post('provision', [ProvisionController::class, 'store'])->middleware([VerifyProvisionKey::class, 'throttle:30,1']);

    // Arquivos da nota (link assinado e temporário).
    Route::get('documents/{tenant}/{id}/{format}', DocumentFileController::class)
        ->whereUuid(['tenant', 'id'])->whereIn('format', ['pdf', 'xml'])
        ->middleware(['signed:relative', 'throttle:60,1'])->name('marketplace.document');

    // API de integração (token técnico da empresa).
    Route::middleware(['auth:sanctum', 'tenant', 'permission:marketplace.integrate', EnsureMarketplaceToken::class, 'throttle:600,1'])->group(function () {
        Route::get('status', [IntegrationController::class, 'status']);
        Route::get('products', [IntegrationController::class, 'products']);
        Route::put('products/{id}/stock', [IntegrationController::class, 'updateStock'])->whereUuid('id');
        Route::post('orders', [IntegrationController::class, 'storeOrder']);
        Route::get('orders/{id}', [IntegrationController::class, 'showOrder']);
        Route::post('orders/{id}/cancel', [IntegrationController::class, 'cancelOrder']);
        Route::post('orders/{id}/invoice', [IntegrationController::class, 'invoiceOrder']);
        Route::get('orders/{id}/invoice', [IntegrationController::class, 'showInvoice']);
    });
});
