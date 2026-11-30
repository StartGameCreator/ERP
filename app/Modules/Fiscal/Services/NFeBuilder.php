<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Fiscal\Models\FiscalEmitter;
use App\Modules\Fiscal\Models\FiscalOperation;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Trade\Models\SalesOrder;
use App\Modules\Trade\Models\SalesOrderItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use NFePHP\Common\UFList;
use NFePHP\NFe\Make;
use stdClass;

/**
 * Monta o XML da NF-e (55) ou NFC-e (65), leiaute 4.00 com os grupos de CBS/IBS, a partir de um pedido de venda
 * FATURADO — os valores vêm dos tributos congelados no faturamento (document_taxes), nunca recalculados aqui.
 * O XML sai sem assinatura; a assinatura e a validação no schema ficam no DocumentIssuer.
 */
class NFeBuilder
{
    /** Forma de pagamento (cadastro) → tPag da NF-e. */
    private const TPAG = ['cash' => '01', 'credit_card' => '03', 'debit_card' => '04', 'boleto' => '15', 'pix' => '17', 'transfer' => '18', 'other' => '99'];

    /** Em homologação a NF-e exige este nome do destinatário (regra de validação 598 do MOC). */
    public const HOMOLOGATION_NAME = 'NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL';

    /** @var list<string> */
    private array $problems = [];

    /**
     * @param  ?array{type: int, since: \DateTimeInterface, reason: string}  $emission  forma de emissão (tpEmis): 1 normal, 4 EPEC, 6/7 SVC, 9 NFC-e off-line
     * @return array{xml: string, key: string, total_cents: int}
     */
    public function fromSalesOrder(SalesOrder $order, FiscalEmitter $emitter, int $model, int $series, int $number, Carbon $issuedAt, ?array $emission = null): array
    {
        $this->problems = [];
        $order->loadMissing(['items.product.unit', 'branch', 'customer']);
        $branch = $order->branch;
        $tenant = Tenant::withoutGlobalScopes()->find($order->tenant_id);
        $operation = FiscalOperation::withoutGlobalScopes()->find($order->fiscal_operation_id);
        $crt = EmitterService::crt($order->tenant_id, $issuedAt);
        $this->require($branch->cnpj, "Informe o CNPJ da filial {$branch->name}.");
        $this->require($branch->state_registration, "Informe a inscrição estadual da filial {$branch->name}.");
        $this->require($branch->city_ibge, "Informe o município (IBGE) da filial {$branch->name}.");
        $this->require($operation, 'O pedido não tem natureza da operação: refature com o módulo fiscal ativo.');
        $this->require($crt, 'Defina o regime tributário da empresa.');
        $this->throwIfProblems();

        $taxes = DB::table('document_taxes')->where('document_type', 'sales_order')->where('document_id', $order->id)->get()->groupBy('item_id');
        $customer = $order->customer;
        $homologation = $emitter->environment === 2;
        // NFC-e e venda do PDV são presenciais: operação interna.
        $interstate = $model === 55 && $order->channel !== 'pos' && $customer->state !== null && $customer->state !== $branch->uf;
        $finalConsumer = (int) $customer->ie_indicator !== 1 || (bool) $customer->final_consumer;

        $make = new Make(EmitterService::SCHEMA);
        $make->setCheckGtin(false);
        $make->taginfNFe($this->std(['versao' => '4.00', 'Id' => null]));
        $make->tagide($this->std([
            'cUF' => UFList::getCodeByUF($branch->uf),
            'cNF' => str_pad((string) random_int(1, 99999999), 8, '0', STR_PAD_LEFT),
            'natOp' => mb_substr($operation->name, 0, 60),
            'mod' => $model, 'serie' => $series, 'nNF' => $number,
            'dhEmi' => $issuedAt->format('Y-m-d\TH:i:sP'),
            'dhSaiEnt' => $model === 55 ? $issuedAt->format('Y-m-d\TH:i:sP') : null,
            'tpNF' => $operation->direction === 'out' ? 1 : 0,
            'idDest' => $interstate ? 2 : 1,
            'cMunFG' => $branch->city_ibge,
            'tpImp' => $model === 65 ? 4 : 1,
            'tpEmis' => $emission['type'] ?? 1,
            'tpAmb' => $emitter->environment,
            'finNFe' => $operation->purpose,
            'indFinal' => $finalConsumer ? 1 : 0,
            'indPres' => $model === 65 ? 1 : 9,          // NFC-e presencial; NF-e "outros"
            'indIntermed' => 0,
            'procEmi' => 0,
            'verProc' => 'ERP-WL 1.0',
            'dhCont' => ($emission['type'] ?? 1) !== 1 ? $emission['since']->format('Y-m-d\TH:i:sP') : null,
            'xJust' => ($emission['type'] ?? 1) !== 1 ? mb_substr((string) $emission['reason'], 0, 256) : null,
        ]));
        $make->tagemit($this->std([
            'xNome' => mb_substr($tenant->legal_name, 0, 60), 'xFant' => mb_substr((string) ($tenant->trade_name ?: $branch->name), 0, 60),
            'IE' => $branch->state_registration, 'IM' => $branch->municipal_registration, 'CRT' => $crt, 'CNPJ' => $branch->cnpj,
        ]));
        $address = $branch->address ?? [];
        $make->tagenderEmit($this->std([
            'xLgr' => $address['street'] ?? 'NAO INFORMADO', 'nro' => $address['number'] ?? 'S/N', 'xCpl' => $address['complement'] ?? null,
            'xBairro' => $address['district'] ?? 'NAO INFORMADO', 'cMun' => $branch->city_ibge, 'xMun' => $this->cityName($branch->city_ibge),
            'UF' => $branch->uf, 'CEP' => preg_replace('/\D/', '', (string) ($address['zip'] ?? '')) ?: null, 'cPais' => '1058', 'xPais' => 'BRASIL',
        ]));
        $this->recipient($make, $customer, $model, $homologation);

        // Só mercadorias: serviços do mesmo pedido vão na NFS-e (9.4C).
        $goods = $order->items->filter(fn ($i) => $i->product?->type !== 'service')->values();
        $expected = (int) $goods->sum(fn ($i) => $i->total_cents - $i->order_discount_cents + $i->taxes_added_cents);
        foreach ($goods as $n => $item) {
            $this->item($make, $n + 1, $item, $taxes[$item->id] ?? collect(), $crt);
        }

        $make->tagtransp($this->std(['modFrete' => 9]));
        $make->tagpag($this->std(['vTroco' => null]));
        $method = $order->payment_method_id ? PaymentMethod::withoutGlobalScopes()->find($order->payment_method_id) : null;
        $tPag = $method ? self::TPAG[$method->type] ?? '99' : ($model === 65 ? '01' : '90');
        $make->tagdetPag($this->std([
            'tPag' => $tPag, 'xPag' => $tPag === '99' ? mb_substr((string) $method?->name, 0, 60) : null,
            'vPag' => $tPag === '90' ? '0.00' : $this->money($expected),
        ]));
        $info = trim(($homologation ? 'Documento emitido em ambiente de homologação, sem valor fiscal. ' : '').($order->notes ?? '')." Pedido {$order->number}.");
        $make->taginfAdic($this->std(['infCpl' => mb_substr($info, 0, 2000)]));

        $xml = $make->getXML();
        $errors = $make->getErrors();
        if ($errors !== []) {
            throw ValidationException::withMessages(['xml' => array_map(fn ($e) => 'XML: '.$e, $errors)]);
        }
        $vNF = (int) round((float) $this->tagValue($xml, 'vNF') * 100);
        if ($vNF !== $expected) {
            throw ValidationException::withMessages(['xml' => "O total do XML ({$this->money($vNF)}) não confere com o das mercadorias do pedido ({$this->money($expected)}). Refature o pedido."]);
        }

        return ['xml' => $xml, 'key' => $make->getChave(), 'total_cents' => $vNF];
    }

    private function recipient(Make $make, Person $customer, int $model, bool $homologation): void
    {
        $document = preg_replace('/\D/', '', (string) $customer->document);
        // NFC-e: consumidor pode não ser identificado; NF-e sempre identifica o destinatário.
        if ($model === 65 && $document === '') {
            return;
        }
        if ($model === 55) {
            $this->require($document, "O cliente {$customer->name} precisa de CPF/CNPJ para NF-e.");
            $this->require($customer->city_ibge, "Informe o município (IBGE) do cliente {$customer->name}.");
            $this->require($customer->state, "Informe a UF do cliente {$customer->name}.");
            $this->throwIfProblems();
        }
        $indicator = $customer->ie_indicator ?: 9;
        $make->tagdest($this->std([
            'xNome' => $homologation ? self::HOMOLOGATION_NAME : mb_substr($customer->name, 0, 60),
            'indIEDest' => $model === 65 ? 9 : $indicator,
            'IE' => $model === 55 && (int) $indicator === 1 ? $customer->state_registration : null,
            'ISUF' => $customer->suframa, 'email' => $customer->email,
            strlen($document) === 14 ? 'CNPJ' : 'CPF' => $document,
        ]));
        if ($customer->city_ibge !== null) {
            $make->tagenderDest($this->std([
                'xLgr' => $customer->street ?: 'NAO INFORMADO', 'nro' => $customer->number ?: 'S/N', 'xCpl' => $customer->complement,
                'xBairro' => $customer->district ?: 'NAO INFORMADO', 'cMun' => $customer->city_ibge, 'xMun' => $this->cityName($customer->city_ibge),
                'UF' => $customer->state, 'CEP' => $customer->zip, 'cPais' => '1058', 'xPais' => 'BRASIL', 'fone' => preg_replace('/\D/', '', (string) $customer->phone) ?: null,
            ]));
        }
    }

    private function item(Make $make, int $n, SalesOrderItem $item, Collection $taxes, int $crt): void
    {
        $product = $item->product;
        $this->require($product->ncm, "Informe o NCM do produto {$product->name}.");
        $this->require($item->cfop, "O item {$product->name} está sem CFOP: refature o pedido com o módulo fiscal.");
        $this->throwIfProblems();
        $byTax = $taxes->keyBy('tax');
        $gross = $item->total_cents + $item->discount_cents;
        $discount = $item->discount_cents + $item->order_discount_cents;
        $qty = number_format((float) $item->quantity, 4, '.', '');
        $unit = number_format($gross / 100 / max((float) $item->quantity, 0.0001), 10, '.', '');
        $gtin = $product->barcode ?: 'SEM GTIN';

        $make->tagprod($this->std([
            'item' => $n, 'cProd' => $product->code, 'cEAN' => $gtin, 'xProd' => mb_substr($item->description, 0, 120), 'NCM' => $product->ncm,
            'CEST' => $product->cest, 'EXTIPI' => $product->ex_tipi, 'CFOP' => $item->cfop, 'uCom' => $product->unit?->code ?? 'UN', 'qCom' => $qty,
            'vUnCom' => $unit, 'vProd' => $this->money($gross), 'cEANTrib' => $gtin, 'uTrib' => $product->unit?->code ?? 'UN', 'qTrib' => $qty,
            'vUnTrib' => $unit, 'vDesc' => $discount > 0 ? $this->money($discount) : null, 'indTot' => 1,
        ]));
        $make->tagimposto($this->std(['item' => $n]));
        $this->icms($make, $n, $product, $byTax, $crt);
        if ($ipi = $byTax->get('ipi')) {
            $make->tagIPI($this->std(['item' => $n, 'cEnq' => json_decode((string) $ipi->details, true)['enquadramento'] ?? '999', 'CST' => $ipi->code,
                'vBC' => $this->money($ipi->base_cents), 'pIPI' => $this->rate($ipi->rate), 'vIPI' => $this->money($ipi->amount_cents)]));
        }
        foreach (['pis' => 'tagPIS', 'cofins' => 'tagCOFINS'] as $tax => $tag) {
            $row = $byTax->get($tax);
            $field = strtoupper($tax);
            $make->{$tag}($this->std($row ? [
                'item' => $n, 'CST' => $row->code, 'vBC' => $this->money($row->base_cents), "p{$field}" => $this->rate($row->rate), "v{$field}" => $this->money($row->amount_cents),
            ] : ['item' => $n, 'CST' => '49', 'vBC' => '0.00', "p{$field}" => '0.0000', "v{$field}" => '0.00']));
        }
        if (($cbs = $byTax->get('cbs')) && ($ibsUf = $byTax->get('ibs_uf')) && ($ibsMun = $byTax->get('ibs_mun'))) {
            $class = json_decode((string) $cbs->details, true)['class_trib'] ?? '000001';
            $make->tagIBSCBS($this->std([
                'item' => $n, 'CST' => $cbs->code, 'cClassTrib' => $class, 'vBC' => $this->money($cbs->base_cents),
                'gIBSUF_pIBSUF' => $this->rate($ibsUf->rate), 'gIBSUF_vIBSUF' => $this->money($ibsUf->amount_cents),
                'gIBSMun_pIBSMun' => $this->rate($ibsMun->rate), 'gIBSMun_vIBSMun' => $this->money($ibsMun->amount_cents),
                'vIBS' => $this->money($ibsUf->amount_cents + $ibsMun->amount_cents),
                'gCBS_pCBS' => $this->rate($cbs->rate), 'gCBS_vCBS' => $this->money($cbs->amount_cents),
            ]));
        }
        if ($difal = $byTax->get('difal')) {
            $details = json_decode((string) $difal->details, true) ?? [];
            if (($details['payer'] ?? null) === 'sender') {
                $fcp = $byTax->get('difal_fcp');
                $make->tagICMSUFDest($this->std([
                    'item' => $n, 'vBCUFDest' => $this->money($difal->base_cents), 'vBCFCPUFDest' => $fcp ? $this->money($fcp->base_cents) : null,
                    'pFCPUFDest' => $fcp ? $this->rate($fcp->rate) : null, 'pICMSUFDest' => $this->rate($difal->rate), 'pICMSInter' => $this->rate($details['interstate_rate'] ?? '0'),
                    'pICMSInterPart' => '100.0000', 'vFCPUFDest' => $fcp ? $this->money($fcp->amount_cents) : null,
                    'vICMSUFDest' => $this->money($difal->amount_cents), 'vICMSUFRemet' => '0.00',
                ]));
            }
        }
    }

    private function icms(Make $make, int $n, Product $product, Collection $byTax, int $crt): void
    {
        $icms = $byTax->get('icms');
        $st = $byTax->get('icms_st');
        $fcp = $byTax->get('fcp');
        $fcpSt = $byTax->get('fcp_st');
        $origin = (int) ($product->origin ?? 0);
        $stFields = $st ? $this->stFields($st, $fcpSt) : [];
        if ($crt !== 3) {
            $credit = $byTax->get('icms_sn_credit');
            $make->tagICMSSN($this->std(['item' => $n, 'orig' => $origin, 'CSOSN' => $icms?->code ?? '102',
                'pCredSN' => $credit ? $this->rate($credit->rate) : null, 'vCredICMSSN' => $credit ? $this->money($credit->amount_cents) : null,
                ...($icms?->code === '900' && $icms->amount_cents > 0 ? ['modBC' => 3, 'vBC' => $this->money($icms->base_cents), 'pICMS' => $this->rate($icms->rate), 'vICMS' => $this->money($icms->amount_cents)] : []),
            ] + $stFields));

            return;
        }
        $details = json_decode((string) $icms?->details, true) ?? [];
        // CST com imposto próprio destacado (00, 10, 20, 51, 70, 90): base, alíquota e valor vão na nota.
        $taxed = $icms !== null && ! ($details['not_taxed'] ?? false);
        $make->tagICMS($this->std(array_filter([
            'item' => $n, 'orig' => $origin, 'CST' => $icms?->code ?? '41',
            ...($taxed ? ['modBC' => 3, 'vBC' => $this->money($icms->base_cents), 'pICMS' => $this->rate($icms->rate), 'vICMS' => $this->money($icms->amount_cents)] : []),
            'pRedBC' => isset($details['reduction_pct']) ? $this->rate($details['reduction_pct']) : null,
            'pDif' => isset($details['deferral_pct']) ? $this->rate($details['deferral_pct']) : null,
            'vICMSOp' => isset($details['deferred_cents']) ? $this->money($icms->amount_cents + $details['deferred_cents']) : null,
            'vICMSDif' => isset($details['deferred_cents']) ? $this->money($details['deferred_cents']) : null,
            'vBCFCP' => $fcp ? $this->money($fcp->base_cents) : null, 'pFCP' => $fcp ? $this->rate($fcp->rate) : null, 'vFCP' => $fcp ? $this->money($fcp->amount_cents) : null,
        ] + $stFields, fn ($v) => $v !== null)));
    }

    /** @return array<string, string|int> */
    private function stFields(object $st, ?object $fcpSt): array
    {
        $d = json_decode((string) $st->details, true) ?? [];

        return array_filter([
            'modBCST' => isset($d['pauta_cents']) ? 5 : 4, // 5 pauta, 4 margem de valor agregado
            'pMVAST' => isset($d['pauta_cents']) ? null : $this->rate($d['mva_adjusted_pct'] ?? $d['mva_pct'] ?? '0'),
            'pRedBCST' => isset($d['reduction_pct']) ? $this->rate($d['reduction_pct']) : null,
            'vBCST' => $this->money($st->base_cents), 'pICMSST' => $this->rate($st->rate), 'vICMSST' => $this->money($st->amount_cents),
            'vBCFCPST' => $fcpSt ? $this->money($fcpSt->base_cents) : null, 'pFCPST' => $fcpSt ? $this->rate($fcpSt->rate) : null, 'vFCPST' => $fcpSt ? $this->money($fcpSt->amount_cents) : null,
        ], fn ($v) => $v !== null);
    }

    private function cityName(?string $code): string
    {
        return mb_substr((string) (DB::table('ibge_municipalities')->where('code', $code)->value('name') ?? 'NAO INFORMADO'), 0, 60);
    }

    private function tagValue(string $xml, string $tag): ?string
    {
        return preg_match("#<{$tag}>([^<]*)</{$tag}>#", $xml, $m) ? $m[1] : null;
    }

    private function require(mixed $value, string $message): void
    {
        if ($value === null || $value === '') {
            $this->problems[] = $message;
        }
    }

    private function throwIfProblems(): void
    {
        if ($this->problems !== []) {
            throw ValidationException::withMessages(['document' => array_values(array_unique($this->problems))]);
        }
    }

    /** @param  array<string, mixed>  $values */
    private function std(array $values): stdClass
    {
        return (object) $values;
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private function rate(string $rate): string
    {
        return number_format((float) $rate, 4, '.', '');
    }
}
