<?php

use App\Modules\Fiscal\Http\Controllers\FiscalProfileController;
use App\Modules\Fiscal\Http\Controllers\ReferenceController;
use Illuminate\Support\Facades\Route;

// Tabelas oficiais: leitura para qualquer usuário autenticado (usadas nos cadastros de produto, filial e pessoa).
Route::middleware(['auth:sanctum'])->prefix('fiscal/reference')->group(function () {
    Route::get('ncms', [ReferenceController::class, 'ncms']);
    Route::get('cfops', [ReferenceController::class, 'cfops']);
    Route::get('csts', [ReferenceController::class, 'csts']);
    Route::get('municipalities', [ReferenceController::class, 'municipalities']);
    Route::get('icms-rate', [ReferenceController::class, 'icmsRate']);
    Route::get('imports', [ReferenceController::class, 'imports']);
});

// Perfil fiscal (regime tributário) da empresa. Não depende do módulo "fiscal": o regime é dado cadastral.
Route::middleware(['auth:sanctum', 'tenant'])->prefix('fiscal')->group(function () {
    Route::get('profile', [FiscalProfileController::class, 'show'])->middleware('permission:fiscal.view,fiscal.manage');
    Route::post('profile', [FiscalProfileController::class, 'store'])->middleware('permission:fiscal.manage');
});
