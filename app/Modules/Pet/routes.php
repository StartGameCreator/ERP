<?php

use App\Modules\Pet\Http\Controllers\PetController;
use Illuminate\Support\Facades\Route;

// Pet (Fase 14): pets e tutores, prontuário veterinário e carteira de vacinação.
Route::middleware(['auth:sanctum', 'tenant', 'module:pet', 'permission:pet.manage'])->prefix('pet')->group(function () {
    Route::get('pets', [PetController::class, 'index']);
    Route::post('pets', [PetController::class, 'store']);
    Route::get('pets/{id}', [PetController::class, 'show'])->whereUuid('id');
    Route::put('pets/{id}', [PetController::class, 'update'])->whereUuid('id');
    Route::post('pets/{id}/records', [PetController::class, 'storeRecord'])->whereUuid('id');
    Route::get('vaccines/due', [PetController::class, 'due']);
});
