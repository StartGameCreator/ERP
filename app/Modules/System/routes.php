<?php

use App\Modules\System\Http\Controllers\SystemHealthController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'permission:system.monitor', 'throttle:120,1'])
    ->prefix('system')
    ->group(function () {
        Route::get('health', [SystemHealthController::class, 'show']);
        Route::get('logs', [SystemHealthController::class, 'logs']);
        Route::get('containers/{id}/logs', [SystemHealthController::class, 'containerLogs'])
            ->where('id', '[A-Za-z0-9][A-Za-z0-9_.-]{0,127}');
    });
