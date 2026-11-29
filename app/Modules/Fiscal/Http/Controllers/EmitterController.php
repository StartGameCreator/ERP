<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Fiscal\Models\FiscalDocument;
use App\Modules\Fiscal\Services\DocumentEvents;
use App\Modules\Fiscal\Services\EmitterService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Configuração de emissão por filial: séries, numeração, CSC da NFC-e e certificado A1. */
class EmitterController
{
    public function __construct(private EmitterService $emitters) {}

    public function show(string $branchId): JsonResponse
    {
        return ApiResponse::success(EmitterService::present($this->emitters->for(Branch::findOrFail($branchId))));
    }

    public function update(Request $request, string $branchId): JsonResponse
    {
        $emitter = $this->emitters->for(Branch::findOrFail($branchId));
        $data = $request->validate([
            'nfe_series' => ['required', 'integer', 'between:0,889'],   // 890–999 são séries reservadas (avulsa/SCAN)
            'nfe_next_number' => ['required', 'integer', 'between:1,999999999'],
            'nfce_series' => ['required', 'integer', 'between:0,889'],
            'nfce_next_number' => ['required', 'integer', 'between:1,999999999'],
            'csc_id' => ['nullable', 'regex:/^\d{1,6}$/'],
            'csc_token' => ['nullable', 'string', 'min:16', 'max:36'],
            'nfse_series' => ['sometimes', 'integer', 'between:1,99999'],
            'nfse_next_number' => ['sometimes', 'integer', 'between:1,999999999999999'],
        ], ['csc_id.regex' => 'O identificador do CSC tem até 6 dígitos.']);
        // Numeração nunca volta para trás de uma nota já emitida na série (duplicidade na SEFAZ).
        foreach ([55 => 'nfe', 65 => 'nfce'] as $model => $prefix) {
            $last = FiscalDocument::query()->where('branch_id', $emitter->branch_id)->where('model', $model)->where('series', $data["{$prefix}_series"])->max('number');
            if ($last !== null && $data["{$prefix}_next_number"] <= $last) {
                throw ValidationException::withMessages(["{$prefix}_next_number" => "Já existe a nota {$last} nesta série: o próximo número deve ser maior."]);
            }
        }
        $lastDps = FiscalDocument::query()->where('branch_id', $emitter->branch_id)->where('model', 99)->where('series', $data['nfse_series'] ?? $emitter->nfse_series)->max('number');
        if (isset($data['nfse_next_number']) && $lastDps !== null && $data['nfse_next_number'] <= $lastDps) {
            throw ValidationException::withMessages(['nfse_next_number' => "Já existe a DPS {$lastDps} nesta série: o próximo número deve ser maior."]);
        }
        if (! $request->filled('csc_token')) {
            unset($data['csc_token']); // vazio = mantém o CSC já guardado
        }
        $emitter->update($data);

        return ApiResponse::success(EmitterService::present($emitter));
    }

    public function certificate(Request $request, string $branchId): JsonResponse
    {
        $emitter = $this->emitters->for(Branch::findOrFail($branchId));
        $data = $request->validate([
            'certificate' => ['required', 'file', 'max:64'],
            'password' => ['required', 'string', 'max:100'],
        ], ['certificate.max' => 'O arquivo do certificado A1 (.pfx) tem no máximo 64 KB.']);
        $this->emitters->storeCertificate($emitter, (string) file_get_contents($data['certificate']->getRealPath()), $data['password']);

        return ApiResponse::success(EmitterService::present($emitter->refresh()));
    }

    /** Certificado autoassinado de teste (só homologação): permite validar XML, assinatura e DANFE sem um A1 real. */
    public function testCertificate(string $branchId): JsonResponse
    {
        $branch = Branch::findOrFail($branchId);
        $emitter = $this->emitters->for($branch);
        if ($emitter->environment !== 2) {
            throw ValidationException::withMessages(['certificate' => 'Certificado de teste só em homologação.']);
        }
        if ($branch->cnpj === null) {
            throw ValidationException::withMessages(['certificate' => 'Informe o CNPJ da filial antes de gerar o certificado de teste.']);
        }
        $tenant = Tenant::query()->findOrFail($branch->tenant_id);
        $test = EmitterService::testCertificate($branch->cnpj, $tenant->legal_name);
        $this->emitters->storeCertificate($emitter, $test['pfx'], $test['password']);

        return ApiResponse::success(EmitterService::present($emitter->refresh()));
    }

    /** Status do serviço da SEFAZ para o modelo (107 = em operação), com a sugestão de contingência. */
    public function status(Request $request, string $branchId, DocumentEvents $events): JsonResponse
    {
        $model = (int) $request->validate(['model' => ['required', Rule::in([55, 65])]])['model'];

        return ApiResponse::success($events->status(Branch::findOrFail($branchId), $model));
    }

    public function activateContingency(Request $request, string $branchId, DocumentEvents $events): JsonResponse
    {
        $data = $request->validate([
            'model' => ['required', Rule::in([55, 65])],
            'mode' => ['required', Rule::in(['svc', 'epec', 'offline'])],
            'reason' => ['required', 'string', 'min:15', 'max:255'],
        ], ['reason.min' => 'A justificativa precisa ter pelo menos 15 caracteres (vai impressa na nota).']);
        $emitter = $events->activateContingency(Branch::findOrFail($branchId), (int) $data['model'], $data['mode'], $data['reason']);

        return ApiResponse::success(EmitterService::present($emitter));
    }

    public function deactivateContingency(Request $request, string $branchId, DocumentEvents $events): JsonResponse
    {
        $model = (int) $request->validate(['model' => ['required', Rule::in([55, 65])]])['model'];

        return ApiResponse::success(EmitterService::present($events->deactivateContingency(Branch::findOrFail($branchId), $model)));
    }
}
