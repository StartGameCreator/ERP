<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Marketplace\Services\Provisioner;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Chamado pelo servidor do marketplace (chave compartilhada) quando uma loja ativa o ERP. */
class ProvisionController
{
    public function store(Request $request, Provisioner $provisioner): JsonResponse
    {
        $data = $request->validate([
            'store_ref' => ['required', 'string', 'max:64'],
            'store_name' => ['required', 'string', 'max:200'],
            'legal_name' => ['nullable', 'string', 'max:200'],
            'tax_id' => ['nullable', 'string', 'regex:/^(\d{11}|\d{14})$/'],
            'owner_name' => ['required', 'string', 'max:255'],
            'owner_email' => ['required', 'email', 'max:255'],
            'webhook_url' => ['required', config('marketplace.allow_http_webhook') ? 'url:http,https' : 'url:https', 'max:500'],
        ]);

        $allowed = config('marketplace.webhook_hosts');
        if ($allowed && ! in_array(parse_url($data['webhook_url'], PHP_URL_HOST), $allowed, true)) {
            throw ValidationException::withMessages(['webhook_url' => 'Endereço de aviso fora dos domínios do marketplace.']);
        }

        $result = $provisioner->provision($data);

        return ApiResponse::success($result, $result['created'] ? 201 : 200);
    }
}
