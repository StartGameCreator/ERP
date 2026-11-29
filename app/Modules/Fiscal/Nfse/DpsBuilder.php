<?php

namespace App\Modules\Fiscal\Nfse;

use App\Modules\Fiscal\Models\FiscalEmitter;
use App\Modules\MasterData\Models\Person;
use App\Modules\Tenants\Models\Branch;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Monta a DPS (Declaração de Prestação de Serviço, leiaute 1.00 do Padrão Nacional) de um serviço do pedido.
 * A NFS-e nacional tem um único serviço (cTribNac) por nota: o emissor agrupa os itens do pedido por código.
 * Os valores vêm dos tributos congelados no faturamento (document_taxes): ISS, retenções e PIS/COFINS.
 * A DPS sai sem assinatura; a assinatura (infDPS) é feita no NfseIssuer.
 */
class DpsBuilder
{
    public const NS = 'http://www.sped.fazenda.gov.br/nfse';

    public const VERSION = '1.00';

    /**
     * @param  Collection<int, object>  $items  itens do mesmo cTribNac (com product e os tributos em ->taxes, por imposto)
     * @return array{xml: string, id: string, total_cents: int}
     */
    public function build(Branch $branch, FiscalEmitter $emitter, ?Person $customer, string $regime, Collection $items, int $series, int $number, Carbon $issuedAt): array
    {
        $problems = [];
        foreach (['cnpj' => 'CNPJ', 'city_ibge' => 'município (IBGE)'] as $field => $label) {
            if (empty($branch->{$field})) {
                $problems[] = "Informe o {$label} da filial {$branch->name}.";
            }
        }
        $first = $items->first();
        if (empty($first->product->national_tax_code)) {
            $problems[] = "Informe o código de tributação nacional (cTribNac) do serviço {$first->product->name}.";
        }
        if ($problems !== []) {
            throw ValidationException::withMessages(['document' => $problems]);
        }
        $cnpj = preg_replace('/\D/', '', (string) $branch->cnpj);
        $id = 'DPS'.$branch->city_ibge.'2'.str_pad($cnpj, 14, '0', STR_PAD_LEFT).str_pad((string) $series, 5, '0', STR_PAD_LEFT).str_pad((string) $number, 15, '0', STR_PAD_LEFT);

        $gross = (int) $items->sum(fn ($i) => $i->total_cents + $i->discount_cents);
        $discount = (int) $items->sum(fn ($i) => $i->discount_cents + $i->order_discount_cents);
        $sum = fn (string $tax) => (int) $items->sum(fn ($i) => (int) ($i->taxes[$tax]->amount_cents ?? 0));
        $iss = $items->map(fn ($i) => $i->taxes['iss'] ?? null)->filter();
        $issRow = $iss->first();
        $issDetails = json_decode((string) $issRow?->details, true) ?? [];
        $withheld = (bool) ($issDetails['withheld'] ?? false);

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dps = $dom->appendChild($dom->createElementNS(self::NS, 'DPS'));
        $dps->setAttribute('versao', self::VERSION);
        $inf = $this->el($dom, $dps, 'infDPS');
        $inf->setAttribute('Id', $id);
        $this->text($dom, $inf, [
            'tpAmb' => (string) $emitter->environment, 'dhEmi' => $issuedAt->format('Y-m-d\TH:i:sP'), 'verAplic' => 'ERP-WL 1.0',
            'serie' => (string) $series, 'nDPS' => (string) $number, 'dCompet' => $issuedAt->toDateString(), 'tpEmit' => '1', 'cLocEmi' => $branch->city_ibge,
        ]);

        $prest = $this->el($dom, $inf, 'prest');
        $this->text($dom, $prest, ['CNPJ' => $cnpj, 'IM' => preg_replace('/\D/', '', (string) $branch->municipal_registration) ?: null]);
        $reg = $this->el($dom, $prest, 'regTrib');
        // opSimpNac: 1 não optante, 2 MEI, 3 ME/EPP do Simples. regApTribSN 1: tributos federais e municipal pelo Simples.
        $simples = ['mei' => '2', 'simples' => '3'][$regime] ?? '1';
        $this->text($dom, $reg, ['opSimpNac' => $simples, 'regApTribSN' => $simples === '3' ? '1' : null, 'regEspTrib' => '0']);

        $document = preg_replace('/\D/', '', (string) $customer?->document);
        if ($customer !== null && $document !== '') {
            $toma = $this->el($dom, $inf, 'toma');
            $this->text($dom, $toma, [strlen($document) === 14 ? 'CNPJ' : 'CPF' => $document, 'xNome' => mb_substr($customer->name, 0, 150)]);
            if ($customer->city_ibge) {
                $end = $this->el($dom, $toma, 'end');
                $nac = $this->el($dom, $end, 'endNac');
                $this->text($dom, $nac, ['cMun' => $customer->city_ibge, 'CEP' => preg_replace('/\D/', '', (string) $customer->zip) ?: null]);
                $this->text($dom, $end, ['xLgr' => mb_substr((string) ($customer->street ?: 'NAO INFORMADO'), 0, 255), 'nro' => mb_substr((string) ($customer->number ?: 'S/N'), 0, 60),
                    'xCpl' => $customer->complement ? mb_substr($customer->complement, 0, 156) : null, 'xBairro' => mb_substr((string) ($customer->district ?: 'NAO INFORMADO'), 0, 60)]);
            }
            $this->text($dom, $toma, ['email' => $customer->email ?: null]);
        }

        $serv = $this->el($dom, $inf, 'serv');
        $loc = $this->el($dom, $serv, 'locPrest');
        $this->text($dom, $loc, ['cLocPrestacao' => $issDetails['municipality'] ?? $branch->city_ibge]);
        $cServ = $this->el($dom, $serv, 'cServ');
        $this->text($dom, $cServ, [
            'cTribNac' => $first->product->national_tax_code,
            'xDescServ' => mb_substr($items->map(fn ($i) => $i->description.(bccomp((string) $i->quantity, '1', 3) !== 0 ? ' ('.rtrim(rtrim((string) $i->quantity, '0'), '.').')' : ''))->implode('; '), 0, 2000),
            'cNBS' => $first->product->nbs ?: null,
        ]);

        $valores = $this->el($dom, $inf, 'valores');
        $this->text($dom, $this->el($dom, $valores, 'vServPrest'), ['vServ' => $this->money($gross)]);
        if ($discount > 0) {
            $this->text($dom, $this->el($dom, $valores, 'vDescCondIncond'), ['vDescIncond' => $this->money($discount)]);
        }
        $trib = $this->el($dom, $valores, 'trib');
        $mun = $this->el($dom, $trib, 'tribMun');
        // tpRetISSQN: 1 não retido, 2 retido pelo tomador. pAliq só no Simples com retenção (nos demais, a alíquota vem
        // dos parâmetros do município no sistema nacional).
        $this->text($dom, $mun, ['tribISSQN' => (string) ($issRow->code ?? '1'), 'pAliq' => $simples === '3' && $withheld ? $this->rate((string) $issRow->rate) : null,
            'tpRetISSQN' => $withheld ? '2' : '1']);
        $fed = $this->el($dom, $trib, 'tribFed');
        $retPis = $sum('ret_pis');
        $retCofins = $sum('ret_cofins');
        $pisRow = $items->map(fn ($i) => $i->taxes['pis'] ?? null)->filter()->first();
        if ($pisRow !== null || $retPis > 0) {
            $pc = $this->el($dom, $fed, 'piscofins');
            $retained = $retPis + $retCofins > 0;
            $this->text($dom, $pc, [
                'CST' => (string) ($pisRow->code ?? '01'),
                'vBCPisCofins' => $this->money((int) $items->sum(fn ($i) => (int) ($i->taxes['pis']->base_cents ?? 0))),
                'pAliqPis' => $this->rate((string) ($retained ? '0.65' : ($pisRow->rate ?? '0'))),
                'pAliqCofins' => $this->rate((string) ($retained ? '3.00' : ($items->map(fn ($i) => $i->taxes['cofins'] ?? null)->filter()->first()->rate ?? '0'))),
                'vPis' => $this->money($retained ? $retPis : $sum('pis')), 'vCofins' => $this->money($retained ? $retCofins : $sum('cofins')),
                'tpRetPisCofins' => $retained ? '1' : '2',
            ]);
        }
        $this->text($dom, $fed, ['vRetCP' => $sum('ret_inss') > 0 ? $this->money($sum('ret_inss')) : null, 'vRetIRRF' => $sum('ret_irrf') > 0 ? $this->money($sum('ret_irrf')) : null,
            'vRetCSLL' => $sum('ret_csll') > 0 ? $this->money($sum('ret_csll')) : null]);
        $tot = $this->el($dom, $trib, 'totTrib');
        $this->text($dom, $tot, ['indTotTrib' => '0']);

        return ['xml' => $dom->saveXML($dom->documentElement), 'id' => $id, 'total_cents' => $gross - $discount];
    }

    private function el(DOMDocument $dom, \DOMNode $parent, string $name): DOMElement
    {
        return $parent->appendChild($dom->createElementNS(self::NS, $name));
    }

    /** @param  array<string, ?string>  $values  nulos são omitidos */
    private function text(DOMDocument $dom, DOMElement $parent, array $values): void
    {
        foreach ($values as $name => $value) {
            if ($value !== null && $value !== '') {
                $node = $parent->appendChild($dom->createElementNS(self::NS, $name));
                $node->appendChild($dom->createTextNode($value));
            }
        }
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private function rate(string $rate): string
    {
        return number_format((float) $rate, 2, '.', '');
    }
}
