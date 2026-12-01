<?php

use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Support\Facades\Route;

// Todas as rotas da API ficam sob /api/v1 (o prefixo /api vem do bootstrap/app.php).
Route::prefix('v1')->group(function () {
    Route::get('health', fn () => ApiResponse::success([
        'status' => 'ok',
        'time' => now()->toIso8601String(),
    ]));

    // Cada módulo registra suas próprias rotas.
    Route::group([], base_path('app/Modules/Identity/routes.php'));
    Route::group([], base_path('app/Modules/Audit/routes.php'));
    Route::group([], base_path('app/Modules/Tenants/routes.php'));
    Route::group([], base_path('app/Modules/Billing/routes.php'));
    Route::group([], base_path('app/Modules/MasterData/routes.php'));
    Route::group([], base_path('app/Modules/Trade/routes.php'));
    Route::group([], base_path('app/Modules/Finance/routes.php'));
    Route::group([], base_path('app/Modules/Fiscal/routes.php'));
    Route::group([], base_path('app/Modules/Pos/routes.php'));
    Route::group([], base_path('app/Modules/Payments/routes.php'));
    Route::group([], base_path('app/Modules/Food/routes.php'));
    Route::group([], base_path('app/Modules/Agenda/routes.php'));
    Route::group([], base_path('app/Modules/Clinic/routes.php'));
    Route::group([], base_path('app/Modules/Pet/routes.php'));
    Route::group([], base_path('app/Modules/Agro/routes.php'));
    Route::group([], base_path('app/Modules/Marketing/routes.php'));
    Route::group([], base_path('app/Modules/System/routes.php'));
    Route::group([], base_path('app/Modules/Marketplace/routes.php'));
});
