<?php

use App\Modules\Clinic\Http\Controllers\ClinicController;
use Illuminate\Support\Facades\Route;

// Clínicas (Fase 13): pacientes (recepção) e prontuário (profissional de saúde).
Route::middleware(['auth:sanctum', 'tenant', 'module:clinicas'])->prefix('clinic')->group(function () {
    Route::middleware('permission:clinic.patients')->group(function () {
        Route::get('patients', [ClinicController::class, 'index']);
        Route::post('patients', [ClinicController::class, 'store']);
        Route::get('patients/{id}', [ClinicController::class, 'show'])->whereUuid('id');
        Route::put('patients/{id}', [ClinicController::class, 'update'])->whereUuid('id');
        Route::post('appointments/{appointmentId}/patient', [ClinicController::class, 'fromAppointment'])->whereUuid('appointmentId');
    });
    Route::middleware('permission:clinic.records')->group(function () {
        Route::get('patients/{id}/records', [ClinicController::class, 'records'])->whereUuid('id');
        Route::post('patients/{id}/records', [ClinicController::class, 'storeRecord'])->whereUuid('id');
        Route::get('records/{recordId}', [ClinicController::class, 'printable'])->whereUuid('recordId');
    });
});
