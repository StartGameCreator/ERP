<?php

use App\Modules\Agenda\Http\Controllers\AgendaController;
use App\Modules\Agenda\Http\Controllers\AgendaSettingsController;
use Illuminate\Support\Facades\Route;

// Agenda (Fase 12): agenda do dia, horários livres, agendamentos, atendimento e configuração.
Route::middleware(['auth:sanctum', 'tenant', 'module:agenda'])->prefix('agenda')->group(function () {
    Route::middleware('permission:agenda.book')->group(function () {
        Route::get('day', [AgendaController::class, 'day']);
        Route::get('services', [AgendaController::class, 'services']);
        Route::get('customers', [AgendaController::class, 'customers']);
        Route::get('availability', [AgendaController::class, 'availability']);
        Route::post('appointments', [AgendaController::class, 'store']);
        Route::put('appointments/{id}', [AgendaController::class, 'update'])->whereUuid('id');
        Route::post('appointments/{id}/status', [AgendaController::class, 'status'])->whereUuid('id');
        Route::post('checkout', [AgendaController::class, 'checkout']);
    });
    Route::middleware('permission:agenda.manage')->group(function () {
        Route::get('professionals', [AgendaSettingsController::class, 'professionals']);
        Route::post('professionals', [AgendaSettingsController::class, 'store']);
        Route::patch('professionals/{id}', [AgendaSettingsController::class, 'update'])->whereUuid('id');
        Route::put('professionals/{id}/hours', [AgendaSettingsController::class, 'hours'])->whereUuid('id');
        Route::put('professionals/{id}/services', [AgendaSettingsController::class, 'services'])->whereUuid('id');
        Route::get('professionals/{id}/blocks', [AgendaSettingsController::class, 'blocks'])->whereUuid('id');
        Route::post('professionals/{id}/blocks', [AgendaSettingsController::class, 'storeBlock'])->whereUuid('id');
        Route::delete('blocks/{blockId}', [AgendaSettingsController::class, 'destroyBlock'])->whereUuid('blockId');
        Route::put('services/{productId}/duration', [AgendaSettingsController::class, 'serviceDuration'])->whereUuid('productId');
        Route::put('slot', [AgendaSettingsController::class, 'slot']);
    });
});
