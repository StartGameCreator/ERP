<?php

use App\Modules\Food\Http\Controllers\DeliveryController;
use App\Modules\Food\Http\Controllers\FoodController;
use App\Modules\Food\Http\Controllers\FoodSettingsController;
use App\Modules\Food\Http\Controllers\KitchenController;
use App\Modules\Food\Http\Controllers\ReservationController;
use Illuminate\Support\Facades\Route;

// Food — restaurantes (Fase 11): salão (mesas e comandas), produção (KDS), delivery/retirada, reservas e configuração.
Route::middleware(['auth:sanctum', 'tenant', 'module:food'])->prefix('food')->group(function () {
    Route::middleware('permission:pos.sell')->group(function () {
        Route::get('floor', [FoodController::class, 'floor']);
        Route::get('menu', [FoodController::class, 'menu']);
        Route::post('tabs', [FoodController::class, 'open']);
        Route::get('tabs/{id}', [FoodController::class, 'show'])->whereUuid('id');
        Route::post('tabs/{id}/items', [FoodController::class, 'addItems'])->whereUuid('id');
        Route::post('tabs/{id}/send', [FoodController::class, 'send'])->whereUuid('id');
        Route::get('tabs/{id}/bill', [FoodController::class, 'bill'])->whereUuid('id');
        Route::post('tabs/{id}/transfer', [FoodController::class, 'transfer'])->whereUuid('id');
        Route::post('tabs/{id}/close', [FoodController::class, 'close'])->whereUuid('id');
        Route::post('tabs/{id}/cancel', [FoodController::class, 'cancel'])->whereUuid('id');
        Route::post('items/{itemId}/cancel', [FoodController::class, 'cancelItem'])->whereUuid('itemId');
        Route::get('kitchen', [KitchenController::class, 'index']);
        Route::post('kitchen/{itemId}/advance', [KitchenController::class, 'advance'])->whereUuid('itemId');
        Route::get('delivery', [DeliveryController::class, 'index']);
        Route::post('tabs/{id}/delivery-status', [DeliveryController::class, 'advance'])->whereUuid('id');
        Route::get('reservations', [ReservationController::class, 'index']);
        Route::post('reservations', [ReservationController::class, 'store']);
        Route::put('reservations/{id}', [ReservationController::class, 'update'])->whereUuid('id');
        Route::post('reservations/{id}/seat', [ReservationController::class, 'seat'])->whereUuid('id');
        Route::post('reservations/{id}/finish', [ReservationController::class, 'finish'])->whereUuid('id');
        Route::get('products/{productId}/modifiers', [FoodSettingsController::class, 'modifiers'])->whereUuid('productId');
    });
    Route::middleware('permission:products.manage')->group(function () {
        Route::get('tables', [FoodSettingsController::class, 'tables']);
        Route::post('tables', [FoodSettingsController::class, 'storeTables']);
        Route::patch('tables/{id}', [FoodSettingsController::class, 'updateTable'])->whereUuid('id');
        Route::put('service-fee', [FoodSettingsController::class, 'serviceFee']);
        Route::put('delivery-fee', [FoodSettingsController::class, 'deliveryFee']);
        Route::put('products/{productId}/modifiers', [FoodSettingsController::class, 'saveModifiers'])->whereUuid('productId');
    });
});
