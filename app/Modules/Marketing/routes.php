<?php

use App\Modules\Marketing\Http\Controllers\MarketingController;
use Illuminate\Support\Facades\Route;

// Marketing e rastreamento (ADR 0031): configuração por nível e leitura pública para as páginas sem login.
Route::middleware(['auth:sanctum', 'permission:settings.manage'])->group(function () {
    Route::get('marketing', [MarketingController::class, 'show']);
    Route::put('marketing', [MarketingController::class, 'update']);
});
Route::get('public/marketing', [MarketingController::class, 'public'])->middleware('throttle:agenda-public');
