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
        if ($product->type === 'service') {
            $errors['product_id'] = 'Serviço é tributado pelo ISS/CBS/IBS de serviços (NFS-e), fora do motor de mercadorias.';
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
            itemNature: in_array($product->sped_item_type, self::PRODUCTION_ITEM_TYPES, true) ? 'production' : 'resale',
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
