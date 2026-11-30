<?php

use App\Modules\Tenants\Http\Controllers\BranchController;
use App\Modules\Tenants\Http\Controllers\BrandController;
use App\Modules\Tenants\Http\Controllers\ClientMapController;
use App\Modules\Tenants\Http\Controllers\DomainController;
use App\Modules\Tenants\Http\Controllers\ResellerController;
use App\Modules\Tenants\Http\Controllers\ResellerDashboardController;
use App\Modules\Tenants\Http\Controllers\TenantController;
use Illuminate\Support\Facades\Route;

// Pública: identidade visual do domínio acessado (tela de login).
Route::get('brand', [BrandController::class, 'current'])->middleware('throttle:60,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::prefix('resellers')->group(function () {
        Route::get('/', [ResellerController::class, 'index'])->middleware('permission:resellers.view');
        Route::post('/', [ResellerController::class, 'store'])->middleware('permission:resellers.manage');
        Route::get('{id}', [ResellerController::class, 'show'])->whereUuid('id')->middleware('permission:resellers.view');
        Route::patch('{id}', [ResellerController::class, 'update'])->whereUuid('id')->middleware('permission:resellers.manage');

        Route::middleware('permission:brand.manage')->whereUuid('id')->group(function () {
            Route::get('{id}/domains', [DomainController::class, 'index']);
            Route::post('{id}/domains', [DomainController::class, 'store']);
            Route::patch('{id}/domains/{domainId}', [DomainController::class, 'update'])->whereUuid('domainId');
            Route::delete('{id}/domains/{domainId}', [DomainController::class, 'destroy'])->whereUuid('domainId');
            Route::post('{id}/domains/{domainId}/verify', [DomainController::class, 'verify'])->whereUuid('domainId')->middleware('throttle:10,1');

            Route::get('{id}/brand', [BrandController::class, 'show']);
            Route::put('{id}/brand', [BrandController::class, 'update']);
            Route::post('{id}/brand/{asset}', [BrandController::class, 'uploadAsset'])->whereIn('asset', ['logo', 'favicon'])->middleware('throttle:20,1');
        });
    });

    Route::prefix('tenants')->group(function () {
        Route::get('/', [TenantController::class, 'index'])->middleware('permission:tenants.view');
        Route::post('/', [TenantController::class, 'store'])->middleware('permission:tenants.manage');
        Route::get('{id}', [TenantController::class, 'show'])->whereUuid('id')->middleware('permission:tenants.view');
        Route::patch('{id}', [TenantController::class, 'update'])->whereUuid('id')->middleware('permission:tenants.manage');
        Route::post('bulk-status', [TenantController::class, 'bulkStatus'])->middleware('permission:tenants.manage');
    });

    Route::get('dashboard/reseller', ResellerDashboardController::class)->middleware('permission:tenants.view');
    // Mapa de clientes: revendedores (só plataforma) e empresas, por UF e município.
    Route::get('dashboard/client-map', ClientMapController::class)->middleware('permission:tenants.view');

    Route::prefix('branches')->group(function () {
        Route::get('/', [BranchController::class, 'index'])->middleware('permission:branches.view');
        Route::post('/', [BranchController::class, 'store'])->middleware('permission:branches.manage');
        Route::get('{id}', [BranchController::class, 'show'])->whereUuid('id')->middleware('permission:branches.view');
        Route::patch('{id}', [BranchController::class, 'update'])->whereUuid('id')->middleware('permission:branches.manage');
        Route::delete('{id}', [BranchController::class, 'destroy'])->whereUuid('id')->middleware('permission:branches.manage');
    });
});
