<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Fiscal\Models\FiscalOperation;
use App\Modules\Fiscal\Support\FiscalContext;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Models\Branch;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Monta o contexto fiscal de um item a partir dos cadastros. Falta de dado essencial é erro explícito
 * (com o campo a corrigir), nunca uma suposição.
 */
class FiscalContextBuilder
{
    /** Tipos de item do SPED que indicam produção do estabelecimento (CFOP x101 em vez de x102). */
    private const PRODUCTION_ITEM_TYPES = ['03', '04', '05'];

    /**
     * Itens da LC 116 cujo ISS é devido no local da prestação ou no domicílio do tomador (art. 3º, incisos, com a
     * LC 157/2016). Os demais: no município do prestador.
     */
    private const ISS_AT_SERVICE_LOCATION = [
        '03.05', '04.22', '04.23', '05.09', '07.02', '07.04', '07.05', '07.09', '07.10', '07.11', '07.12', '07.16', '07.17', '07.18', '07.19',
        '10.04', '11.01', '11.02', '11.04', '12.01', '12.02', '12.03', '12.04', '12.05', '12.06', '12.07', '12.08', '12.09', '12.10', '12.11',
        '12.12', '12.14', '12.15', '12.16', '12.17', '14.14', '15.01', '15.09', '16.01', '16.02', '17.05', '17.10', '20.01', '20.02', '20.03', '22.01',
    ];

    public function __construct(private FiscalProfileService $profiles) {}

    /**
     * Destinatário: pessoa (cliente/fornecedor) ou, na transferência, outra filial da empresa.
     * $presential: venda presencial no PDV — a operação é interna, na UF da loja, qualquer que seja o endereço do cliente.
     */
    public function build(FiscalOperation $operation, Branch $branch, Product $product, Person|Branch $recipient, Carbon $date, bool $presential = false): FiscalContext
    {
        $errors = [];
        $profile = $this->profiles->current($branch->tenant_id, $date);
        if ($profile === null) {
            $errors['regime'] = 'Defina o regime tributário da empresa vigente em '.$date->format('d/m/Y').'.';
        }
        if ($branch->uf === null) {
            $errors['branch_id'] = "Informe a UF da filial {$branch->name} (dados fiscais do estabelecimento).";
        }
        $service = $product->type === 'service';
        if ($service && $product->service_code === null) {
            $errors['product_id'] = "Informe o item da lista de serviços (LC 116) do serviço {$product->name}.";
        }
        if ($service && $branch->city_ibge === null) {
            $errors['branch_id'] = "Informe o município (IBGE) da filial {$branch->name}: é onde o ISS é devido.";
        }
        if ($operation->kind === 'transfer' && ! $recipient instanceof Branch) {
            $errors['destination_branch_id'] = 'Transferência é para outra filial da empresa.';
        }
        if ($recipient instanceof Branch && $recipient->id === $branch->id) {
            $errors['destination_branch_id'] = 'Escolha uma filial diferente da de origem.';
        }

        [$ufDestination, $type, $finalConsumer] = $recipient instanceof Branch
            ? [$recipient->uf, 'contributor', false]
            : $this->person($recipient);
        if ($presential) {
            $ufDestination = $branch->uf;
        }
        if ($ufDestination === null) {
            $errors[$recipient instanceof Branch ? 'destination_branch_id' : 'person_id'] = 'Informe a UF do destinatário.';
        }
        $municipality = null;
        if ($service) {
            // Regra geral: ISS no município do estabelecimento prestador; exceções do art. 3º: no local da prestação
            // (aqui, o município do tomador).
            $municipality = in_array($product->service_code, self::ISS_AT_SERVICE_LOCATION, true) && $recipient instanceof Person && $recipient->city_ibge
                ? $recipient->city_ibge : $branch->city_ibge;
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return new FiscalContext(
            date: $date,
            operation: $operation,
            tenantId: $branch->tenant_id,
            regime: $profile->regime,
            crt: $profile->crt,
            ufOrigin: $branch->uf,
            ufDestination: $ufDestination,
            recipientType: $type,
            finalConsumer: $finalConsumer,
            productId: $product->id,
            ncm: $product->ncm,
            cest: $product->cest,
            productOrigin: (int) ($product->origin ?? 0),
            itemNature: $service ? 'service' : (in_array($product->sped_item_type, self::PRODUCTION_ITEM_TYPES, true) ? 'production' : 'resale'),
            serviceCode: $service ? $product->service_code : null,
            municipality: $municipality,
            nationalTaxCode: $service ? $product->national_tax_code : null,
            recipientIsCompany: $recipient instanceof Person && strlen(preg_replace('/\D/', '', (string) $recipient->document)) === 14,
            federalRetentions: $service ? array_values($product->federal_retentions ?? []) : [],
        );
    }

    /**
     * indIEDest: 1 contribuinte, 2 isento, 9 (ou não informado) não contribuinte.
     * Não contribuinte é sempre consumidor final (art. 155, §2º, VII, CF; EC 87/2015).
     *
     * @return array{0: ?string, 1: string, 2: bool}
     */
    private function person(Person $person): array
    {
        $type = match ((int) $person->ie_indicator) {
            1 => 'contributor',
            2 => 'exempt',
            default => 'non_contributor',
        };

        return [$person->state, $type, $type === 'non_contributor' || (bool) $person->final_consumer];
    }
}
