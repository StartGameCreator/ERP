<?php

namespace App\Modules\Fiscal\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/**
 * Lê o XML de uma NF-e (modelo 55/65) — de preferência o nfeProc (nota + protocolo de autorização).
 * Segurança: recusa DOCTYPE (entidades externas / "billion laughs"), não acessa rede e limita o tamanho.
 * Valores monetários saem em centavos inteiros; quantidades como texto decimal.
 */
final class NFeXmlParser
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    private DOMXPath $xp;

    /** @return array<string, mixed> */
    public static function parse(string $xml): array
    {
        return (new self)->read($xml);
    }

    /** @return array<string, mixed> */
    private function read(string $xml): array
    {
        $xml = (string) preg_replace('/^\xEF\xBB\xBF/', '', trim($xml));
        if ($xml === '' || strlen($xml) > self::MAX_BYTES) {
            throw new RuntimeException('Arquivo vazio ou maior que 2 MB.');
        }
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new RuntimeException('XML com DOCTYPE/ENTITY não é aceito.');
        }
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $loaded) {
            throw new RuntimeException('Arquivo não é um XML válido.');
        }
        $this->xp = new DOMXPath($dom);
        $this->xp->registerNamespace('n', 'http://www.portalfiscal.inf.br/nfe');

        $inf = $this->node('//n:infNFe');
        if ($inf === null) {
            throw new RuntimeException('XML não é de NF-e (falta infNFe).');
        }
        $key = preg_replace('/\D/', '', (string) $inf->getAttribute('Id'));
        if (strlen($key) !== 44) {
            throw new RuntimeException('Chave de acesso inválida no XML.');
        }
        $status = (int) $this->text('//n:protNFe/n:infProt/n:cStat');

        return [
            'access_key' => $key,
            'model' => (int) $this->text('//n:ide/n:mod', $inf),
            'series' => (int) $this->text('//n:ide/n:serie', $inf),
            'number' => (int) $this->text('//n:ide/n:nNF', $inf),
            'issued_at' => $this->text('//n:ide/n:dhEmi', $inf) ?? $this->text('//n:ide/n:dEmi', $inf),
            'operation_name' => $this->text('//n:ide/n:natOp', $inf),
            'direction' => (int) $this->text('//n:ide/n:tpNF', $inf), // 1 saída do emitente (= entrada para nós)
            'environment' => (int) $this->text('//n:ide/n:tpAmb', $inf),
            'emitter' => [
                'document' => $this->text('//n:emit/n:CNPJ', $inf) ?? $this->text('//n:emit/n:CPF', $inf),
                'name' => $this->text('//n:emit/n:xNome', $inf),
                'trade_name' => $this->text('//n:emit/n:xFant', $inf),
                'state_registration' => $this->text('//n:emit/n:IE', $inf),
                'crt' => (int) $this->text('//n:emit/n:CRT', $inf),
                'street' => $this->text('//n:emit/n:enderEmit/n:xLgr', $inf), 'number' => $this->text('//n:emit/n:enderEmit/n:nro', $inf),
                'district' => $this->text('//n:emit/n:enderEmit/n:xBairro', $inf), 'city_ibge' => $this->text('//n:emit/n:enderEmit/n:cMun', $inf),
                'city' => $this->text('//n:emit/n:enderEmit/n:xMun', $inf), 'state' => $this->text('//n:emit/n:enderEmit/n:UF', $inf),
                'zip' => $this->text('//n:emit/n:enderEmit/n:CEP', $inf), 'phone' => $this->text('//n:emit/n:enderEmit/n:fone', $inf),
            ],
            'recipient_document' => $this->text('//n:dest/n:CNPJ', $inf) ?? $this->text('//n:dest/n:CPF', $inf),
            'items' => $this->items(),
            'totals' => $this->totals(),
            'installments' => $this->installments(),
            'authorized' => in_array($status, [100, 150], true),
            'protocol' => $this->text('//n:protNFe/n:infProt/n:nProt'),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function items(): array
    {
        $items = [];
        foreach ($this->xp->query('//n:det') as $det) {
            $p = fn (string $tag) => $this->text("n:prod/n:{$tag}", $det);
            $gtin = $p('cEAN');
            $items[] = [
                'position' => (int) $det->getAttribute('nItem'),
                'supplier_code' => (string) $p('cProd'),
                'description' => mb_substr((string) $p('xProd'), 0, 120),
                'gtin' => $gtin !== null && preg_match('/^\d{8,14}$/', $gtin) ? $gtin : null,
                'ncm' => $p('NCM'), 'cest' => $p('CEST'), 'cfop' => (string) $p('CFOP'),
                'unit' => mb_substr((string) $p('uCom'), 0, 6),
                'quantity' => bcadd((string) $p('qCom'), '0', 4),
                'gross_cents' => self::cents($p('vProd')),
                'discount_cents' => self::cents($p('vDesc')),
                'freight_cents' => self::cents($p('vFrete')),
                'insurance_cents' => self::cents($p('vSeg')),
                'other_cents' => self::cents($p('vOutro')),
                'taxes' => $this->itemTaxes($det),
            ];
        }
        if ($items === []) {
            throw new RuntimeException('A nota não tem itens.');
        }

        return $items;
    }

    /** @return array<string, mixed> */
    private function itemTaxes(DOMElement $det): array
    {
        $icms = $this->node('n:imposto/n:ICMS/*', $det);
        $ipi = $this->node('n:imposto/n:IPI/n:IPITrib', $det) ?? $this->node('n:imposto/n:IPI/n:IPINT', $det);
        $pis = $this->node('n:imposto/n:PIS/*', $det);
        $cofins = $this->node('n:imposto/n:COFINS/*', $det);
        $ibs = $this->node('n:imposto/n:IBSCBS', $det);
        $v = fn (?DOMElement $n, string $tag) => $n ? $this->text("n:{$tag}", $n) : null;
        $deep = fn (?DOMElement $n, string $path) => $n ? $this->text($path, $n) : null;

        return array_filter([
            'icms' => $icms ? array_filter([
                'cst' => $v($icms, 'CST'), 'csosn' => $v($icms, 'CSOSN'), 'origin' => $v($icms, 'orig'),
                'base_cents' => self::cents($v($icms, 'vBC')), 'rate' => $v($icms, 'pICMS'), 'amount_cents' => self::cents($v($icms, 'vICMS')),
                'st_base_cents' => self::cents($v($icms, 'vBCST')), 'st_amount_cents' => self::cents($v($icms, 'vICMSST')),
                'fcp_st_cents' => self::cents($v($icms, 'vFCPST')), 'sn_credit_rate' => $v($icms, 'pCredSN'), 'sn_credit_cents' => self::cents($v($icms, 'vCredICMSSN')),
            ], fn ($x) => $x !== null && $x !== 0) : null,
            'ipi' => $ipi ? array_filter(['cst' => $v($ipi, 'CST'), 'base_cents' => self::cents($v($ipi, 'vBC')), 'rate' => $v($ipi, 'pIPI'), 'amount_cents' => self::cents($v($ipi, 'vIPI'))], fn ($x) => $x !== null && $x !== 0) : null,
            'pis' => $pis ? array_filter(['cst' => $v($pis, 'CST'), 'base_cents' => self::cents($v($pis, 'vBC')), 'rate' => $v($pis, 'pPIS'), 'amount_cents' => self::cents($v($pis, 'vPIS'))], fn ($x) => $x !== null && $x !== 0) : null,
            'cofins' => $cofins ? array_filter(['cst' => $v($cofins, 'CST'), 'base_cents' => self::cents($v($cofins, 'vBC')), 'rate' => $v($cofins, 'pCOFINS'), 'amount_cents' => self::cents($v($cofins, 'vCOFINS'))], fn ($x) => $x !== null && $x !== 0) : null,
            'ibs_cbs' => $ibs ? array_filter([
                'cst' => $v($ibs, 'CST'), 'class_trib' => $v($ibs, 'cClassTrib'), 'base_cents' => self::cents($deep($ibs, 'n:gIBSCBS/n:vBC')),
                'ibs_uf_cents' => self::cents($deep($ibs, 'n:gIBSCBS/n:gIBSUF/n:vIBSUF')), 'ibs_mun_cents' => self::cents($deep($ibs, 'n:gIBSCBS/n:gIBSMun/n:vIBSMun')),
                'cbs_cents' => self::cents($deep($ibs, 'n:gIBSCBS/n:gCBS/n:vCBS')),
            ], fn ($x) => $x !== null && $x !== 0) : null,
        ]);
    }

    /** @return array<string, int> */
    private function totals(): array
    {
        $map = ['vBC' => 'icms_base', 'vICMS' => 'icms', 'vST' => 'icms_st', 'vFCPST' => 'fcp_st', 'vProd' => 'products', 'vFrete' => 'freight', 'vSeg' => 'insurance',
            'vDesc' => 'discount', 'vIPI' => 'ipi', 'vPIS' => 'pis', 'vCOFINS' => 'cofins', 'vOutro' => 'other', 'vNF' => 'total'];
        $totals = [];
        foreach ($map as $tag => $key) {
            $totals[$key] = self::cents($this->text("//n:total/n:ICMSTot/n:{$tag}"));
        }

        return $totals;
    }

    /** @return list<array{number: ?string, due_date: ?string, amount_cents: int}> */
    private function installments(): array
    {
        $list = [];
        foreach ($this->xp->query('//n:cobr/n:dup') as $dup) {
            $list[] = ['number' => $this->text('n:nDup', $dup), 'due_date' => $this->text('n:dVenc', $dup), 'amount_cents' => self::cents($this->text('n:vDup', $dup))];
        }

        return $list;
    }

    private function node(string $path, ?DOMElement $context = null): ?DOMElement
    {
        $found = $this->xp->query($path, $context)?->item(0);

        return $found instanceof DOMElement ? $found : null;
    }

    private function text(string $path, ?DOMElement $context = null): ?string
    {
        $value = $this->node($path, $context)?->textContent;

        return $value === null || trim($value) === '' ? null : trim($value);
    }

    /** "12.34" → 1234 (meio-para-cima no centavo); nulo → 0. */
    public static function cents(?string $value): int
    {
        if ($value === null || ! is_numeric($value)) {
            return 0;
        }

        return (int) bcadd(bcmul($value, '100', 4), '0.5', 0);
    }
}
