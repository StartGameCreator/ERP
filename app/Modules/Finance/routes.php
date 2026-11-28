<?php

use App\Modules\Finance\Http\Controllers\AccountController;
use App\Modules\Finance\Http\Controllers\CashSessionController;
use App\Modules\Finance\Http\Controllers\FinancialCategoryController;
use App\Modules\Finance\Http\Controllers\ReconciliationController;
use App\Modules\Finance\Http\Controllers\ReportController;
use App\Modules\Finance\Http\Controllers\TitleController;
use Illuminate\Support\Facades\Route;

// Financeiro (Fase 8): usuário de empresa com o módulo "financeiro" contratado.
Route::middleware(['auth:sanctum', 'tenant', 'module:financeiro'])->prefix('finance')->group(function () {
    $view = 'permission:finance.view';
    $manage = 'permission:finance.manage';

    Route::get('categories', [FinancialCategoryController::class, 'index'])->middleware($view);
    Route::post('categories', [FinancialCategoryController::class, 'store'])->middleware($manage);
    Route::put('categories/{id}', [FinancialCategoryController::class, 'update'])->whereUuid('id')->middleware($manage);
    Route::delete('categories/{id}', [FinancialCategoryController::class, 'destroy'])->whereUuid('id')->middleware($manage);

    Route::get('accounts', [AccountController::class, 'index'])->middleware('permission:finance.view,cash.operate');
    Route::post('accounts', [AccountController::class, 'store'])->middleware($manage);
    Route::put('accounts/{id}', [AccountController::class, 'update'])->whereUuid('id')->middleware($manage);
    Route::get('accounts/{id}/statement', [AccountController::class, 'statement'])->whereUuid('id')->middleware($view);
    Route::post('accounts/{id}/entries', [AccountController::class, 'entry'])->whereUuid('id')->middleware($manage);
    Route::post('transfers', [AccountController::class, 'transfer'])->middleware($manage);

    Route::get('titles', [TitleController::class, 'index'])->middleware($view);
    Route::post('titles', [TitleController::class, 'store'])->middleware($manage);
    Route::get('titles/{id}', [TitleController::class, 'show'])->whereUuid('id')->middleware($view);
    Route::put('titles/{id}', [TitleController::class, 'update'])->whereUuid('id')->middleware($manage);
    Route::post('titles/{id}/cancel', [TitleController::class, 'cancel'])->whereUuid('id')->middleware($manage);
    Route::get('titles/{id}/charges', [TitleController::class, 'charges'])->whereUuid('id')->middleware($view);
    Route::post('titles/{id}/settle', [TitleController::class, 'settle'])->whereUuid('id')->middleware($manage);
    Route::post('settlements/{id}/reverse', [TitleController::class, 'reverse'])->whereUuid('id')->middleware($manage);

    Route::get('cash-sessions', [CashSessionController::class, 'index'])->middleware('permission:finance.view,cash.operate');
    Route::post('cash-sessions', [CashSessionController::class, 'open'])->middleware('permission:finance.manage,cash.operate');
    Route::get('cash-sessions/{id}', [CashSessionController::class, 'show'])->whereUuid('id')->middleware('permission:finance.view,cash.operate');
    Route::post('cash-sessions/{id}/close', [CashSessionController::class, 'close'])->whereUuid('id')->middleware('permission:finance.manage,cash.operate');

    Route::get('cash-flow', [ReportController::class, 'cashFlow'])->middleware($view);
    Route::get('settings', [ReportController::class, 'settings'])->middleware($view);
    Route::put('settings', [ReportController::class, 'updateSettings'])->middleware($manage);

    Route::get('statement-imports', [ReconciliationController::class, 'imports'])->middleware($view);
    Route::post('statement-imports', [ReconciliationController::class, 'import'])->middleware([$manage, 'throttle:20,1']);
    Route::get('statement-lines', [ReconciliationController::class, 'lines'])->middleware($view);
    Route::get('statement-lines/{id}/candidates', [ReconciliationController::class, 'candidates'])->whereUuid('id')->middleware($view);
    Route::post('statement-lines/{id}/match', [ReconciliationController::class, 'match'])->whereUuid('id')->middleware($manage);
    Route::post('statement-lines/{id}/unmatch', [ReconciliationController::class, 'unmatch'])->whereUuid('id')->middleware($manage);
    Route::post('statement-lines/{id}/ignore', [ReconciliationController::class, 'ignore'])->whereUuid('id')->middleware($manage);
    Route::post('statement-lines/{id}/entry', [ReconciliationController::class, 'createEntry'])->whereUuid('id')->middleware($manage);
});
