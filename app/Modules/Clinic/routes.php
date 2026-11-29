<?php

use App\Modules\Clinic\Http\Controllers\ClinicController;
use App\Modules\Clinic\Http\Controllers\InsuranceController;
use Illuminate\Support\Facades\Route;

// Clínicas (Fase 13): pacientes (recepção), prontuário (profissional de saúde) e convênios (faturamento).
Route::middleware(['auth:sanctum', 'tenant', 'module:clinicas'])->prefix('clinic')->group(function () {
    Route::middleware('permission:clinic.patients')->group(function () {
        Route::get('patients', [ClinicController::class, 'index']);
        Route::post('patients', [ClinicController::class, 'store']);
        Route::get('patients/{id}', [ClinicController::class, 'show'])->whereUuid('id');
        Route::put('patients/{id}', [ClinicController::class, 'update'])->whereUuid('id');
        Route::post('appointments/{appointmentId}/patient', [ClinicController::class, 'fromAppointment'])->whereUuid('appointmentId');
        // Convênios na recepção: consultar operadoras/planos, carteirinhas e concluir atendimento só de convênio.
        Route::get('insurers', [InsuranceController::class, 'insurers']);
        Route::get('cards', [InsuranceController::class, 'cardsOfPerson']);
        Route::get('patients/{id}/cards', [InsuranceController::class, 'cards'])->whereUuid('id');
        Route::post('patients/{id}/cards', [InsuranceController::class, 'storeCard'])->whereUuid('id');
        Route::patch('cards/{cardId}', [InsuranceController::class, 'updateCard'])->whereUuid('cardId');
        Route::post('appointments/{appointmentId}/conclude', [InsuranceController::class, 'conclude'])->whereUuid('appointmentId');
    });
    Route::middleware('permission:clinic.billing')->group(function () {
        Route::post('insurers', [InsuranceController::class, 'storeInsurer']);
        Route::patch('insurers/{id}', [InsuranceController::class, 'updateInsurer'])->whereUuid('id');
        Route::post('insurers/{id}/plans', [InsuranceController::class, 'storePlan'])->whereUuid('id');
        Route::patch('plans/{planId}', [InsuranceController::class, 'updatePlan'])->whereUuid('planId');
        Route::put('insurers/{id}/prices', [InsuranceController::class, 'prices'])->whereUuid('id');
        Route::get('claims', [InsuranceController::class, 'claims']);
        Route::get('batches', [InsuranceController::class, 'batches']);
        Route::post('batches', [InsuranceController::class, 'storeBatch']);
        Route::get('batches/{id}', [InsuranceController::class, 'showBatch'])->whereUuid('id');
        Route::post('batches/{id}/settle', [InsuranceController::class, 'settle'])->whereUuid('id');
        Route::get('batches/{id}/export', [InsuranceController::class, 'export'])->whereUuid('id');
    });
    Route::middleware('permission:clinic.records')->group(function () {
        Route::get('patients/{id}/records', [ClinicController::class, 'records'])->whereUuid('id');
        Route::post('patients/{id}/records', [ClinicController::class, 'storeRecord'])->whereUuid('id');
        Route::get('records/{recordId}', [ClinicController::class, 'printable'])->whereUuid('recordId');
    });
});
