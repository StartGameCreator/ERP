<?php

use App\Modules\Pos\Http\Controllers\PosChargeController;
use App\Modules\Pos\Http\Controllers\PosController;
use Illuminate\Support\Facades\Route;

// PDV (frente de caixa): usuário de empresa com o módulo "pdv" no plano e a permissão de vender no PDV.
Route::middleware(['auth:sanctum', 'tenant', 'module:pdv', 'permission:pos.sell'])->prefix('pos')->group(function () {
    Route::get('bootstrap', [PosController::class, 'bootstrap']);
    Route::get('lookup', [PosController::class, 'lookup']);
    Route::post('sales', [PosController::class, 'sell']);
    // SEUPDV off-line (Fase 18): catálogo para guardar no aparelho e envio das vendas feitas sem internet.
    Route::get('catalog', [PosController::class, 'catalog']);
    Route::post('sync', [PosController::class, 'sync'])->middleware('throttle:30,1');
    // Pix com QR e maquininha Point (Fase 10B).
    Route::middleware('module:pagamentos')->group(function () {
        Route::post('charges', [PosChargeController::class, 'store']);
        Route::post('charges/{id}/refresh', [PosChargeController::class, 'refresh'])->whereUuid('id');
        Route::post('charges/{id}/cancel', [PosChargeController::class, 'cancel'])->whereUuid('id');
    });
});
