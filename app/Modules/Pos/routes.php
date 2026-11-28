<?php

use App\Modules\Pos\Http\Controllers\PosController;
use Illuminate\Support\Facades\Route;

// PDV (frente de caixa): usuário de empresa com o módulo "pdv" no plano e a permissão de vender no PDV.
Route::middleware(['auth:sanctum', 'tenant', 'module:pdv', 'permission:pos.sell'])->prefix('pos')->group(function () {
    Route::get('bootstrap', [PosController::class, 'bootstrap']);
    Route::get('lookup', [PosController::class, 'lookup']);
    Route::post('sales', [PosController::class, 'sell']);
});
