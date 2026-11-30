<?php

namespace App\Modules\MasterData\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Consulta de CNPJ e CEP na BrasilAPI (pública, gratuita). Devolve os dados já no formato do
 * cadastro de pessoas. null = não encontrado; LookupUnavailable = serviço fora do ar.
 */
class BrasilApi
{
    /** @return array<string,?string>|null */
    public function cnpj(string $cnpj): ?array
    {
        $data = $this->get("cnpj/v1/{$cnpj}");
        if ($data === null) {
            return null;
        }
        $phone = preg_replace('/\D/', '', (string) ($data['ddd_telefone_1'] ?? ''));

        return [
            'kind' => 'company',
            'document' => $cnpj,
            'name' => $data['razao_social'] ?? null,
            'trade_name' => ($data['nome_fantasia'] ?? '') ?: null,
            'email' => isset($data['email']) && $data['email'] ? mb_strtolower($data['email']) : null,
            'phone' => $phone !== '' ? $phone : null,
            'zip' => isset($data['cep']) ? preg_replace('/\D/', '', (string) $data['cep']) : null,
            'street' => trim(($data['descricao_tipo_de_logradouro'] ?? '').' '.($data['logradouro'] ?? '')) ?: null,
            'number' => $data['numero'] ?? null,
            'complement' => ($data['complemento'] ?? '') ?: null,
            'district' => $data['bairro'] ?? null,
            'city' => $data['municipio'] ?? null,
            'city_ibge' => isset($data['codigo_municipio_ibge']) ? (string) $data['codigo_municipio_ibge'] : null,
            'state' => $data['uf'] ?? null,
            'situation' => $data['descricao_situacao_cadastral'] ?? null,
        ];
    }

    /** @return array<string,?string>|null */
    public function cep(string $cep): ?array
    {
        $data = $this->get("cep/v2/{$cep}");
        if ($data === null) {
            return null;
        }

        return [
            'zip' => $cep,
            'street' => $data['street'] ?? null,
            'district' => $data['neighborhood'] ?? null,
            'city' => $data['city'] ?? null,
            'state' => $data['state'] ?? null,
        ];
    }

    /** @return array<string,mixed>|null */
    private function get(string $path): ?array
    {
        return Cache::remember('brasilapi:'.$path, now()->addDay(), function () use ($path) {
            try {
                $response = Http::baseUrl((string) config('erp.brasilapi.url'))
                    ->timeout((int) config('erp.brasilapi.timeout'))
                    ->acceptJson()
                    ->withUserAgent('ERP-White-Label')
                    ->get($path);
            } catch (ConnectionException $e) {
                throw new LookupUnavailable('Serviço de consulta indisponível. Preencha os dados manualmente.', 0, $e);
            }

            if ($response->notFound() || $response->status() === 400) {
                return null;
            }
            if (! $response->successful()) {
                throw new LookupUnavailable('Serviço de consulta indisponível. Preencha os dados manualmente.');
            }

            try {
                return (array) $response->json();
            } catch (Throwable) {
                throw new LookupUnavailable('Resposta inválida do serviço de consulta.');
            }
        });
    }
}
