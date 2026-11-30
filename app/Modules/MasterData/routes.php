<?php

use App\Modules\MasterData\Http\Controllers\CategoryController;
use App\Modules\MasterData\Http\Controllers\ImportController;
use App\Modules\MasterData\Http\Controllers\LookupController;
use App\Modules\MasterData\Http\Controllers\PaymentMethodController;
use App\Modules\MasterData\Http\Controllers\PaymentTermController;
use App\Modules\MasterData\Http\Controllers\PersonController;
use App\Modules\MasterData\Http\Controllers\PriceTableController;
use App\Modules\MasterData\Http\Controllers\PrivacyController;
use App\Modules\MasterData\Http\Controllers\ProductController;
use App\Modules\MasterData\Http\Controllers\UnitController;
use Illuminate\Support\Facades\Route;

// Cadastros-base da empresa (Fase 6): só usuários de empresa ('tenant').
Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
    $crud = function (string $uri, string $controller, string $view, string $manage) {
        Route::get($uri, [$controller, 'index'])->middleware("permission:{$view}");
        Route::post($uri, [$controller, 'store'])->middleware("permission:{$manage}");
        Route::match(['put', 'patch'], "{$uri}/{id}", [$controller, 'update'])->whereUuid('id')->middleware("permission:{$manage}");
        Route::delete("{$uri}/{id}", [$controller, 'destroy'])->whereUuid('id')->middleware("permission:{$manage}");
    };

    $crud('people', PersonController::class, 'people.view', 'people.manage');
    Route::get('people/{id}', [PersonController::class, 'show'])->whereUuid('id')->middleware('permission:people.view');

    $crud('products', ProductController::class, 'products.view', 'products.manage');
    Route::get('products/{id}', [ProductController::class, 'show'])->whereUuid('id')->middleware('permission:products.view');
    Route::get('products/{id}/price', [ProductController::class, 'price'])->whereUuid('id')->middleware('permission:products.view');

    $crud('units', UnitController::class, 'products.view', 'products.manage');
    $crud('categories', CategoryController::class, 'products.view', 'products.manage');
    $crud('price-tables', PriceTableController::class, 'products.view', 'products.manage');
    Route::get('price-tables/{id}/items', [PriceTableController::class, 'items'])->whereUuid('id')->middleware('permission:products.view');
    Route::put('price-tables/{id}/items', [PriceTableController::class, 'saveItems'])->whereUuid('id')->middleware('permission:products.manage');

    $crud('payment-methods', PaymentMethodController::class, 'people.view,products.view,settings.manage', 'settings.manage');
    $crud('payment-terms', PaymentTermController::class, 'people.view,products.view,settings.manage', 'settings.manage');

    // LGPD (ADR 0029): relatório dos dados do titular e anonimização.
    Route::get('people/{id}/privacy-export', [PrivacyController::class, 'export'])->whereUuid('id')->middleware('permission:people.manage');
    Route::post('people/{id}/anonymize', [PrivacyController::class, 'anonymize'])->whereUuid('id')->middleware(['permission:people.manage', 'throttle:10,1']);
    Route::get('lookup/cnpj/{cnpj}', [LookupController::class, 'cnpj'])->middleware(['permission:people.manage', 'throttle:30,1']);
    Route::get('lookup/cep/{cep}', [LookupController::class, 'cep'])->middleware(['permission:people.manage', 'throttle:60,1']);

    Route::get('imports/{entity}/template', [ImportController::class, 'template'])->whereIn('entity', ['people', 'products']);
    Route::post('imports/people', [ImportController::class, 'run'])->defaults('entity', 'people')->middleware(['permission:people.manage', 'throttle:10,1']);
    Route::post('imports/products', [ImportController::class, 'run'])->defaults('entity', 'products')->middleware(['permission:products.manage', 'throttle:10,1']);
});
