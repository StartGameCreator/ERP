<?php

use App\Modules\Inventory\Http\Controllers\StockController;
use App\Modules\Trade\Http\Controllers\PurchaseOrderController;
use App\Modules\Trade\Http\Controllers\SalesOrderController;
use Illuminate\Support\Facades\Route;

// Estoque, compras e vendas (Fase 7): usuário de empresa com o módulo "estoque" contratado.
Route::middleware(['auth:sanctum', 'tenant', 'module:estoque'])->group(function () {
    Route::prefix('stock')->group(function () {
        Route::get('balances', [StockController::class, 'balances'])->middleware('permission:stock.view');
        Route::get('movements', [StockController::class, 'movements'])->middleware('permission:stock.view');
        Route::post('adjustments', [StockController::class, 'adjust'])->middleware('permission:stock.manage');
        Route::post('counts', [StockController::class, 'count'])->middleware('permission:stock.manage');
        Route::post('transfers', [StockController::class, 'transfer'])->middleware('permission:stock.manage');
        Route::get('settings', [StockController::class, 'settings'])->middleware('permission:stock.view');
        Route::put('settings', [StockController::class, 'updateSettings'])->middleware('permission:settings.manage');
    });

    Route::prefix('sales-orders')->group(function () {
        Route::get('/', [SalesOrderController::class, 'index'])->middleware('permission:sales.view');
        Route::post('/', [SalesOrderController::class, 'store'])->middleware('permission:sales.manage');
        Route::get('{id}', [SalesOrderController::class, 'show'])->whereUuid('id')->middleware('permission:sales.view');
        Route::put('{id}', [SalesOrderController::class, 'update'])->whereUuid('id')->middleware('permission:sales.manage');
        Route::post('{id}/{action}', [SalesOrderController::class, 'action'])->whereUuid('id')
            ->whereIn('action', ['confirm', 'invoice', 'cancel', 'approve', 'convert'])->middleware('permission:sales.manage');
        Route::post('{id}/returns', [SalesOrderController::class, 'returnItems'])->whereUuid('id')->middleware('permission:sales.manage');
    });

    Route::prefix('purchase-orders')->group(function () {
        Route::get('/', [PurchaseOrderController::class, 'index'])->middleware('permission:purchases.view');
        Route::post('/', [PurchaseOrderController::class, 'store'])->middleware('permission:purchases.manage');
        Route::get('{id}', [PurchaseOrderController::class, 'show'])->whereUuid('id')->middleware('permission:purchases.view');
        Route::put('{id}', [PurchaseOrderController::class, 'update'])->whereUuid('id')->middleware('permission:purchases.manage');
        Route::post('{id}/{action}', [PurchaseOrderController::class, 'action'])->whereUuid('id')
            ->whereIn('action', ['send', 'receive', 'cancel'])->middleware('permission:purchases.manage');
        Route::post('{id}/returns', [PurchaseOrderController::class, 'returnItems'])->whereUuid('id')->middleware('permission:purchases.manage');
    });
});
