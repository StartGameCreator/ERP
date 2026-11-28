<?php

use App\Modules\Fiscal\Http\Controllers\FiscalProfileController;
use App\Modules\Fiscal\Http\Controllers\FiscalSettingsController;
use App\Modules\Fiscal\Http\Controllers\OperationController;
use App\Modules\Fiscal\Http\Controllers\ReferenceController;
use App\Modules\Fiscal\Http\Controllers\RuleController;
use App\Modules\Fiscal\Http\Controllers\SimulatorController;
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

// Motor de regras (Fase 9.2): módulo "fiscal" do plano. A plataforma mantém as regras-base (compartilhadas);
// a empresa consulta essas e mantém as suas exceções.
Route::middleware(['auth:sanctum', 'module:fiscal'])->prefix('fiscal')->group(function () {
    $view = 'permission:fiscal.view,fiscal.manage';
    $manage = 'permission:fiscal.manage';

    Route::get('operations', [OperationController::class, 'index'])->middleware($view);
    Route::post('operations', [OperationController::class, 'store'])->middleware($manage);
    Route::put('operations/{id}', [OperationController::class, 'update'])->whereUuid('id')->middleware($manage);

    Route::get('rules', [RuleController::class, 'index'])->middleware($view);
    Route::post('rules', [RuleController::class, 'store'])->middleware($manage);
    Route::put('rules/{id}', [RuleController::class, 'update'])->whereUuid('id')->middleware($manage);
    Route::delete('rules/{id}', [RuleController::class, 'destroy'])->whereUuid('id')->middleware($manage);

    Route::post('simulate', SimulatorController::class)->middleware(['tenant', $view]);

    // Parâmetros de cálculo da empresa (Fase 9.3).
    Route::get('settings', [FiscalSettingsController::class, 'show'])->middleware(['tenant', $view]);
    Route::put('settings', [FiscalSettingsController::class, 'update'])->middleware(['tenant', $manage]);
    Route::put('simples-credit-rates', [FiscalSettingsController::class, 'creditRate'])->middleware(['tenant', $manage]);
});
