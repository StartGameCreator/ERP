<?php

namespace App\Modules\Fiscal\Support;

use App\Modules\Fiscal\Models\FiscalOperation;
use Illuminate\Support\Carbon;

/**
 * Tudo que o motor precisa saber de uma operação de um item — e nada mais. Imutável.
 * Montado pelo FiscalContextBuilder a partir de filial, destinatário, produto e natureza da operação.
 */
final readonly class FiscalContext
{
    public function __construct(
        public Carbon $date,
        public FiscalOperation $operation,
        public string $tenantId,
        public string $regime,          // mei | simples | presumido | real
        public int $crt,
        public string $ufOrigin,
        public string $ufDestination,
        public string $recipientType,   // contributor | exempt | non_contributor
        public bool $finalConsumer,
        public ?string $productId,
        public ?string $ncm,
        public ?string $cest,
        public int $productOrigin,
        public string $itemNature,      // resale | production | service
        public ?string $serviceCode = null,      // item da LC 116 (serviços)
        public ?string $municipality = null,     // município de incidência do ISS (IBGE)
        public ?string $nationalTaxCode = null,  // cTribNac da NFS-e
        public bool $recipientIsCompany = false, // tomador pessoa jurídica (retenções federais)
        /** @var list<string> */
        public array $federalRetentions = [],
    ) {}

    public function isService(): bool
    {
        return $this->itemNature === 'service';
    }

    public function scope(): string
    {
        return $this->ufOrigin === $this->ufDestination ? 'state' : 'interstate';
    }

    /** CRT 1, 2 e 4 informam CSOSN; CRT 3 (regime normal) informa CST. */
    public function usesCsosn(): bool
    {
        return $this->crt !== 3;
    }

    /** @return array<string, mixed> valores para comparar com as condições das regras */
    public function conditionValues(): array
    {
        return [
            'operation_kind' => $this->operation->kind,
            'operation_id' => $this->operation->id,
            'issuer_regime' => $this->regime,
            'uf_origin' => $this->ufOrigin,
            'uf_destination' => $this->ufDestination,
            'scope' => $this->scope(),
            'recipient_type' => $this->recipientType,
            'final_consumer' => $this->finalConsumer,
            'cest' => $this->cest,
            'product_origin' => $this->productOrigin,
            'item_nature' => $this->itemNature,
            'product_id' => $this->productId,
            'service_code' => $this->serviceCode,
            'municipality' => $this->municipality,
        ];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'date' => $this->date->toDateString(),
            'operation' => ['id' => $this->operation->id, 'kind' => $this->operation->kind, 'name' => $this->operation->name],
            'regime' => $this->regime, 'crt' => $this->crt,
            'uf_origin' => $this->ufOrigin, 'uf_destination' => $this->ufDestination, 'scope' => $this->scope(),
            'recipient_type' => $this->recipientType, 'final_consumer' => $this->finalConsumer,
            'ncm' => $this->ncm, 'cest' => $this->cest, 'product_origin' => $this->productOrigin, 'item_nature' => $this->itemNature,
            'service_code' => $this->serviceCode, 'municipality' => $this->municipality, 'national_tax_code' => $this->nationalTaxCode,
            'recipient_is_company' => $this->recipientIsCompany, 'federal_retentions' => $this->federalRetentions,
        ];
    }
}
