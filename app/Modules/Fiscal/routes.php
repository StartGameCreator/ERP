<?php

use App\Modules\Fiscal\Http\Controllers\AssessmentController;
use App\Modules\Fiscal\Http\Controllers\EmitterController;
use App\Modules\Fiscal\Http\Controllers\FiscalDocumentController;
use App\Modules\Fiscal\Http\Controllers\FiscalProfileController;
use App\Modules\Fiscal\Http\Controllers\FiscalSettingsController;
use App\Modules\Fiscal\Http\Controllers\InboundController;
use App\Modules\Fiscal\Http\Controllers\LalurController;
use App\Modules\Fiscal\Http\Controllers\NumberGapController;
use App\Modules\Fiscal\Http\Controllers\OperationController;
use App\Modules\Fiscal\Http\Controllers\ParameterController;
use App\Modules\Fiscal\Http\Controllers\ReferenceController;
use App\Modules\Fiscal\Http\Controllers\RuleController;
use App\Modules\Fiscal\Http\Controllers\SimulatorController;
use App\Modules\Fiscal\Http\Controllers\SpedController;
use Illuminate\Support\Facades\Route;

// Tabelas oficiais: leitura para qualquer usuário autenticado (usadas nos cadastros de produto, filial e pessoa).
Route::middleware(['auth:sanctum'])->prefix('fiscal/reference')->group(function () {
    Route::get('ncms', [ReferenceController::class, 'ncms']);
    Route::get('cfops', [ReferenceController::class, 'cfops']);
    Route::get('csts', [ReferenceController::class, 'csts']);
    Route::get('municipalities', [ReferenceController::class, 'municipalities']);
    Route::get('icms-rate', [ReferenceController::class, 'icmsRate']);
    Route::get('imports', [ReferenceController::class, 'imports']);
});

// Perfil fiscal (regime tributário) da empresa. Não depende do módulo "fiscal": o regime é dado cadastral.
Route::middleware(['auth:sanctum', 'tenant'])->prefix('fiscal')->group(function () {
    Route::get('profile', [FiscalProfileController::class, 'show'])->middleware('permission:fiscal.view,fiscal.manage');
    Route::post('profile', [FiscalProfileController::class, 'store'])->middleware('permission:fiscal.manage');
});

// Motor de regras (Fase 9.2): módulo "fiscal" do plano. A plataforma mantém as regras-base (compartilhadas);
// a empresa consulta essas e mantém as suas exceções.
Route::middleware(['auth:sanctum', 'module:fiscal'])->prefix('fiscal')->group(function () {
    $view = 'permission:fiscal.view,fiscal.manage';
    $manage = 'permission:fiscal.manage';

    Route::get('operations', [OperationController::class, 'index'])->middleware($view);
    Route::post('operations', [OperationController::class, 'store'])->middleware($manage);
    Route::put('operations/{id}', [OperationController::class, 'update'])->whereUuid('id')->middleware($manage);

    Route::get('rules', [RuleController::class, 'index'])->middleware($view);
    Route::post('rules', [RuleController::class, 'store'])->middleware($manage);
    Route::put('rules/{id}', [RuleController::class, 'update'])->whereUuid('id')->middleware($manage);
    Route::delete('rules/{id}', [RuleController::class, 'destroy'])->whereUuid('id')->middleware($manage);

    Route::post('simulate', SimulatorController::class)->middleware(['tenant', $view]);

    // Parâmetros de cálculo da empresa (Fase 9.3).
    Route::get('settings', [FiscalSettingsController::class, 'show'])->middleware(['tenant', $view]);
    Route::put('settings', [FiscalSettingsController::class, 'update'])->middleware(['tenant', $manage]);
    Route::put('simples-credit-rates', [FiscalSettingsController::class, 'creditRate'])->middleware(['tenant', $manage]);
});

// Documentos eletrônicos (Fase 9.4): configuração do emissor por filial e notas (NF-e 55 / NFC-e 65).
Route::middleware(['auth:sanctum', 'tenant', 'module:fiscal'])->prefix('fiscal')->group(function () {
    $view = 'permission:fiscal.view,fiscal.manage,fiscal.issue';
    $manage = 'permission:fiscal.manage';
    $issue = 'permission:fiscal.issue';

    Route::get('emitters/{branchId}', [EmitterController::class, 'show'])->whereUuid('branchId')->middleware($view);
    Route::put('emitters/{branchId}', [EmitterController::class, 'update'])->whereUuid('branchId')->middleware($manage);
    Route::post('emitters/{branchId}/certificate', [EmitterController::class, 'certificate'])->whereUuid('branchId')->middleware($manage);
    Route::post('emitters/{branchId}/test-certificate', [EmitterController::class, 'testCertificate'])->whereUuid('branchId')->middleware($manage);
    // 9.4B: status do serviço e contingência.
    Route::get('emitters/{branchId}/status', [EmitterController::class, 'status'])->whereUuid('branchId')->middleware($view);
    Route::post('emitters/{branchId}/contingency', [EmitterController::class, 'activateContingency'])->whereUuid('branchId')->middleware($manage);
    Route::delete('emitters/{branchId}/contingency', [EmitterController::class, 'deactivateContingency'])->whereUuid('branchId')->middleware($manage);
    Route::get('number-gaps', [NumberGapController::class, 'index'])->middleware($view);
    Route::post('number-gaps', [NumberGapController::class, 'store'])->middleware($manage);

    Route::get('documents', [FiscalDocumentController::class, 'index'])->middleware($view);
    Route::post('documents', [FiscalDocumentController::class, 'store'])->middleware($issue);
    Route::get('documents/{id}', [FiscalDocumentController::class, 'show'])->whereUuid('id')->middleware($view);
    Route::get('documents/{id}/xml', [FiscalDocumentController::class, 'xml'])->whereUuid('id')->middleware($view);
    Route::get('documents/{id}/danfe', [FiscalDocumentController::class, 'danfe'])->whereUuid('id')->middleware($view);
    // 9.4B: envio, consulta e eventos.
    Route::post('documents/{id}/transmit', [FiscalDocumentController::class, 'transmit'])->whereUuid('id')->middleware($issue);
    Route::post('documents/{id}/consult', [FiscalDocumentController::class, 'consult'])->whereUuid('id')->middleware($issue);
    Route::post('documents/{id}/cancel', [FiscalDocumentController::class, 'cancel'])->whereUuid('id')->middleware($issue);
    Route::post('documents/{id}/correction', [FiscalDocumentController::class, 'correction'])->whereUuid('id')->middleware($issue);
    Route::get('documents/{id}/events/{eventId}/xml', [FiscalDocumentController::class, 'eventXml'])->whereUuid(['id', 'eventId'])->middleware($view);
});

// Notas de entrada (Fase 9.5): XML da NF-e do fornecedor → conferência → entrada no estoque e contas a pagar.
Route::middleware(['auth:sanctum', 'tenant', 'module:fiscal', 'module:estoque'])->prefix('fiscal/inbound')->group(function () {
    $view = 'permission:purchases.view,purchases.manage';
    $manage = 'permission:purchases.manage';

    Route::get('/', [InboundController::class, 'index'])->middleware($view);
    Route::post('/', [InboundController::class, 'store'])->middleware($manage);
    Route::get('{id}', [InboundController::class, 'show'])->whereUuid('id')->middleware($view);
    Route::put('{id}', [InboundController::class, 'update'])->whereUuid('id')->middleware($manage);
    Route::post('{id}/receive', [InboundController::class, 'receive'])->whereUuid('id')->middleware($manage);
    Route::post('{id}/discard', [InboundController::class, 'discard'])->whereUuid('id')->middleware($manage);
    Route::get('{id}/xml', [InboundController::class, 'xml'])->whereUuid('id')->middleware($view);
});

// Apurações (Fase 9.6, parte A: Simples Nacional e MEI).
Route::middleware(['auth:sanctum', 'tenant', 'module:fiscal'])->prefix('fiscal/assessments')->group(function () {
    $view = 'permission:fiscal.view,fiscal.manage';
    $manage = 'permission:fiscal.manage';

    Route::get('/', [AssessmentController::class, 'show'])->middleware($view);
    Route::get('history', [AssessmentController::class, 'history'])->middleware($view);
    Route::post('close', [AssessmentController::class, 'close'])->middleware($manage);
    Route::post('{id}/reopen', [AssessmentController::class, 'reopen'])->whereUuid('id')->middleware($manage);
    Route::get('inputs', [AssessmentController::class, 'inputs'])->middleware($view);
    Route::put('inputs', [AssessmentController::class, 'saveInputs'])->middleware($manage);

    // LALUR/LACS (Lucro Real).
    Route::get('lalur', [LalurController::class, 'index'])->middleware($view);
    Route::post('lalur', [LalurController::class, 'store'])->middleware($manage);
    Route::delete('lalur/{id}', [LalurController::class, 'destroy'])->whereUuid('id')->middleware($manage);
});

// SPED (Fase 9.7): EFD ICMS/IPI por estabelecimento e EFD-Contribuições pela empresa.
Route::middleware(['auth:sanctum', 'tenant', 'module:fiscal'])->prefix('fiscal/sped')->group(function () {
    $view = 'permission:fiscal.view,fiscal.manage';
    $manage = 'permission:fiscal.manage';

    Route::get('/', [SpedController::class, 'index'])->middleware($view);
    Route::post('/', [SpedController::class, 'store'])->middleware($manage);
    Route::get('settings', [SpedController::class, 'settings'])->middleware($view);
    Route::put('settings', [SpedController::class, 'updateSettings'])->middleware($manage);
    Route::get('{id}', [SpedController::class, 'show'])->whereUuid('id')->middleware($view);
    Route::get('{id}/download', [SpedController::class, 'download'])->whereUuid('id')->middleware($view);
});

// Parâmetros fiscais com vigência, mantidos pela plataforma (salário mínimo…).
Route::middleware(['auth:sanctum'])->prefix('fiscal/parameters')->group(function () {
    Route::get('/', [ParameterController::class, 'index'])->middleware('permission:fiscal.view,fiscal.manage,platform.manage');
    Route::post('/', [ParameterController::class, 'store'])->middleware('permission:platform.manage');
});
