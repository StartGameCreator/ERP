<?php

use App\Modules\Agro\Http\Controllers\AgroController;
use Illuminate\Support\Facades\Route;

// Agro (Fase 15): fazendas, talhões, safras, plantios, caderno de campo e resultado da safra.
Route::middleware(['auth:sanctum', 'tenant', 'module:agro', 'permission:agro.manage'])->prefix('agro')->group(function () {
    Route::get('farms', [AgroController::class, 'farms']);
    Route::post('farms', [AgroController::class, 'storeFarm']);
    Route::patch('farms/{id}', [AgroController::class, 'updateFarm'])->whereUuid('id');
    Route::post('farms/{id}/fields', [AgroController::class, 'storeField'])->whereUuid('id');
    Route::patch('fields/{fieldId}', [AgroController::class, 'updateField'])->whereUuid('fieldId');
    Route::get('products', [AgroController::class, 'products']);
    Route::get('seasons', [AgroController::class, 'seasons']);
    Route::post('seasons', [AgroController::class, 'storeSeason']);
    Route::get('seasons/{id}', [AgroController::class, 'showSeason'])->whereUuid('id');
    Route::patch('seasons/{id}', [AgroController::class, 'updateSeason'])->whereUuid('id');
    Route::post('seasons/{id}/plantings', [AgroController::class, 'storePlanting'])->whereUuid('id');
    Route::post('plantings/{plantingId}/operations', [AgroController::class, 'storeOperation'])->whereUuid('plantingId');
    Route::post('operations/{operationId}/cancel', [AgroController::class, 'cancelOperation'])->whereUuid('operationId');
});
