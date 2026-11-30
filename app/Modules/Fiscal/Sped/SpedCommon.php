<?php

namespace App\Modules\Fiscal\Sped;

use App\Modules\Tenants\Models\Tenant;

/**
 * Registros comuns aos dois arquivos: contador (0100), participantes (0150), unidades (0190) e itens (0200),
 * e o C100 (mesmo leiaute nas duas escriturações).
 */
final class SpedCommon
{
    /** Campos do contador exigidos no 0100. */
    public const ACCOUNTANT_FIELDS = ['name', 'cpf', 'crc', 'cnpj', 'zip', 'street', 'number', 'complement', 'district', 'phone', 'email', 'city_ibge'];

    public static function accountant(SpedWriter $w, Tenant $tenant): void
    {
        $a = $tenant->fiscal_sped['accountant'] ?? [];
        if (($a['name'] ?? '') === '' || ($a['cpf'] ?? '') === '' || ($a['crc'] ?? '') === '') {
            $w->errors[] = 'Informe os dados do contador (nome, CPF, CRC e e-mail) nas configurações do SPED.';
        }
        $w->add('0100', [mb_substr((string) ($a['name'] ?? ''), 0, 100), SpedWriter::digits($a['cpf'] ?? ''), mb_substr((string) ($a['crc'] ?? ''), 0, 15),
            SpedWriter::digits($a['cnpj'] ?? ''), SpedWriter::digits($a['zip'] ?? ''), mb_substr((string) ($a['street'] ?? ''), 0, 60), mb_substr((string) ($a['number'] ?? ''), 0, 10),
            mb_substr((string) ($a['complement'] ?? ''), 0, 60), mb_substr((string) ($a['district'] ?? ''), 0, 60), SpedWriter::digits($a['phone'] ?? ''), '',
            (string) ($a['email'] ?? ''), (string) ($a['city_ibge'] ?? '')]);
    }

    /** 0150, 0190 e 0200 (nesta ordem) com o que os documentos citaram. */
    public static function references(SpedWriter $w, SpedData $data): void
    {
        ksort($data->participants);
        foreach ($data->participants as $fields) {
            $w->add('0150', $fields);
        }
        ksort($data->units);
        foreach ($data->units as $code => $name) {
            $w->add('0190', [$code, mb_substr($name, 0, 100)]);
        }
        ksort($data->items);
        foreach ($data->items as $code => $item) {
            $fields = [$code, mb_substr($item['name'], 0, 255), $item['barcode'], '', $item['unit'], $item['type'], $item['ncm'], $item['ex_tipi'],
                $item['ncm'] ? substr($item['ncm'], 0, 2) : '', '', ''];
            // CEST só existe no 0200 da EFD ICMS/IPI.
            $w->add('0200', $w->kind === 'icms_ipi' ? [...$fields, $item['cest']] : $fields);
        }
    }

    /**
     * C100 de uma nota própria ou de entrada. Cancelada/denegada: só identificação (Guia Prático, C100, exceção 1).
     *
     * @param  array<string, mixed>  $sums  totais do documento: gross, discount, icms_base, icms, st_base, st, ipi, pis, cofins, freight, insurance, other
     */
    public static function c100(SpedWriter $w, string $direction, string $issuer, ?string $participant, int $model, string $codSit, int $series, int $number,
        ?string $key, ?\DateTimeInterface $issued, ?\DateTimeInterface $moved, int $totalCents, string $payment, array $sums): void
    {
        if ($codSit !== '00') {
            $w->add('C100', [$direction, $issuer, '', $model, $codSit, $series, $number, $key, ...array_fill(0, 20, '')]);

            return;
        }
        $nfce = $model === 65;
        $m = fn (string $k) => SpedWriter::money((int) ($sums[$k] ?? 0));
        $w->add('C100', [
            $direction, $issuer, $nfce ? '' : $participant, $model, $codSit, $series, $number, $key, SpedWriter::date($issued), SpedWriter::date($moved),
            SpedWriter::money($totalCents), $payment, $m('discount'), '0,00', $m('gross'), ($sums['freight'] ?? 0) > 0 ? '1' : '9', $m('freight'), $m('insurance'), $m('other'),
            $m('icms_base'), $m('icms'), $nfce ? '' : $m('st_base'), $nfce ? '' : $m('st'), $nfce ? '' : $m('ipi'), $nfce ? '' : $m('pis'), $nfce ? '' : $m('cofins'),
            $nfce ? '' : '0,00', $nfce ? '' : '0,00',
        ]);
    }

    /**
     * Totais de um documento a partir das linhas (os totais do C100 batem com a soma dos analíticos).
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, int>
     */
    public static function sums(array $lines): array
    {
        $s = ['gross' => 0, 'discount' => 0, 'icms_base' => 0, 'icms' => 0, 'st_base' => 0, 'st' => 0, 'ipi' => 0, 'pis' => 0, 'cofins' => 0];
        foreach ($lines as $l) {
            $s['gross'] += $l['gross_cents'];
            $s['discount'] += $l['discount_cents'];
            $s['icms_base'] += $l['icms_base_cents'];
            $s['icms'] += $l['icms_cents'];
            $s['st_base'] += $l['st_base_cents'];
            $s['st'] += $l['st_cents'];
            $s['ipi'] += $l['ipi']['cents'] ?? 0;
            $s['pis'] += $l['pis']['cents'] ?? $l['pis_credit_cents'] ?? 0;
            $s['cofins'] += $l['cofins']['cents'] ?? $l['cofins_credit_cents'] ?? 0;
        }

        return $s;
    }
}
