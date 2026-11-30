<?php

namespace App\Modules\Fiscal\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Importa tabelas oficiais grandes (NCM, municípios IBGE, CEST, cClassTrib). Cada importação substitui o
 * conjunto inteiro numa transação (tudo ou nada) e fica registrada com fonte e versão.
 */
class ReferenceImporter
{
    public const NCM_URL = 'https://portalunico.siscomex.gov.br/classif/api/publico/nomenclatura/download/json';

    public const MUNICIPALITIES_URL = 'https://servicodados.ibge.gov.br/api/v1/localidades/municipios';

    /** NCM/TIPI do Portal Único Siscomex (JSON oficial). */
    public function ncm(?string $file = null): int
    {
        $json = json_decode($this->content($file, self::NCM_URL), true, flags: JSON_THROW_ON_ERROR);
        $items = $json['Nomenclaturas'] ?? throw new RuntimeException('Arquivo de NCM sem a lista "Nomenclaturas".');

        $rows = [];
        foreach ($items as $item) {
            $code = preg_replace('/\D/', '', (string) $item['Codigo']);
            if ($code === '' || strlen($code) > 8) {
                continue;
            }
            $act = trim(implode(' ', array_filter([$item['Tipo_Ato_Ini'] ?? null, $item['Numero_Ato_Ini'] ?? null])).(isset($item['Ano_Ato_Ini']) ? '/'.$item['Ano_Ato_Ini'] : ''));
            $rows[] = [
                'code' => $code,
                'level' => strlen($code),
                'description' => mb_substr(trim((string) $item['Descricao']), 0, 1000),
                'valid_from' => $this->brDate($item['Data_Inicio']) ?? '1900-01-01',
                'valid_until' => ($end = $this->brDate($item['Data_Fim'] ?? null)) && $end < '9999-01-01' ? $end : null,
                'legal_act' => $act !== '' ? mb_substr($act, 0, 100) : null,
            ];
        }

        return $this->replace('fiscal_ncms', 'ncm', $rows, $file ?? self::NCM_URL, $json['Data_Ultima_Atualizacao_NCM'] ?? null);
    }

    /** Municípios do IBGE (API de localidades). */
    public function municipalities(?string $file = null): int
    {
        $items = json_decode($this->content($file, self::MUNICIPALITIES_URL), true, flags: JSON_THROW_ON_ERROR);
        $rows = [];
        foreach ($items as $m) {
            $uf = $m['microrregiao']['mesorregiao']['UF']['sigla'] ?? $m['regiao-imediata']['regiao-intermediaria']['UF']['sigla'] ?? null;
            if ($uf === null) {
                throw new RuntimeException("Município {$m['id']} sem UF no arquivo do IBGE.");
            }
            $rows[] = ['code' => (string) $m['id'], 'name' => $m['nome'], 'uf' => $uf];
        }

        return $this->replace('ibge_municipalities', 'municipalities', $rows, $file ?? self::MUNICIPALITIES_URL, null);
    }

    /**
     * CEST (Convênio ICMS 142/2018) a partir de CSV com ";" e cabeçalho:
     * cest;segmento;descricao;ncm (prefixos separados por vírgula);inicio (AAAA-MM-DD);fim;ato
     */
    public function cest(string $file): int
    {
        $rows = [];
        foreach ($this->csv($file, ['cest', 'segmento', 'descricao', 'ncm', 'inicio']) as $r) {
            $rows[] = [
                'code' => preg_replace('/\D/', '', $r['cest']),
                'segment' => $r['segmento'] ?: null,
                'description' => mb_substr($r['descricao'], 0, 1000),
                'ncm_prefixes' => json_encode(array_values(array_filter(array_map(fn ($n) => preg_replace('/\D/', '', $n), explode(',', $r['ncm']))))),
                'valid_from' => $r['inicio'],
                'valid_until' => ($r['fim'] ?? '') ?: null,
                'legal_act' => ($r['ato'] ?? '') ?: 'Convênio ICMS 142/2018',
            ];
        }

        return $this->replace('fiscal_cests', 'cest', $rows, $file, null);
    }

    /**
     * Classificação tributária CBS/IBS (cClassTrib) a partir de CSV com ";" e cabeçalho mínimo:
     * cclasstrib;cst;descricao;reducao_ibs;reducao_cbs;inicio;fim;ato — demais colunas são guardadas em "attributes".
     */
    public function classTrib(string $file): int
    {
        $rows = [];
        foreach ($this->csv($file, ['cclasstrib', 'cst', 'descricao', 'inicio']) as $r) {
            $known = ['cclasstrib', 'cst', 'descricao', 'reducao_ibs', 'reducao_cbs', 'inicio', 'fim', 'ato'];
            $rows[] = [
                'code' => str_pad(preg_replace('/\D/', '', $r['cclasstrib']), 6, '0', STR_PAD_LEFT),
                'cst' => str_pad(preg_replace('/\D/', '', $r['cst']), 3, '0', STR_PAD_LEFT),
                'description' => mb_substr($r['descricao'], 0, 1000),
                'ibs_reduction_pct' => $this->decimal($r['reducao_ibs'] ?? '0'),
                'cbs_reduction_pct' => $this->decimal($r['reducao_cbs'] ?? '0'),
                'attributes' => json_encode(array_diff_key($r, array_flip($known)), JSON_UNESCAPED_UNICODE),
                'valid_from' => $r['inicio'],
                'valid_until' => ($r['fim'] ?? '') ?: null,
                'legal_act' => ($r['ato'] ?? '') ?: 'LC 214/2025 – tabela cClassTrib (Portal da NF-e)',
            ];
        }

        return $this->replace('fiscal_class_trib', 'class_trib', $rows, $file, null);
    }

    private function replace(string $table, string $dataset, array $rows, string $source, ?string $version): int
    {
        if ($rows === []) {
            throw new RuntimeException("Nenhum registro válido para importar em {$dataset}.");
        }
        DB::transaction(function () use ($table, $dataset, $rows, $source, $version) {
            DB::table($table)->delete();
            foreach (array_chunk($rows, 1000) as $chunk) {
                DB::table($table)->insert($chunk);
            }
            DB::table('fiscal_reference_imports')->insert(['dataset' => $dataset, 'source' => mb_substr($source, 0, 500), 'version' => $version, 'rows' => count($rows), 'imported_at' => now()]);
        });

        return count($rows);
    }

    private function content(?string $file, string $url): string
    {
        if ($file !== null) {
            if (! is_readable($file)) {
                throw new RuntimeException("Arquivo não encontrado: {$file}");
            }

            return (string) preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($file));
        }
        $response = Http::timeout(120)->withUserAgent('ERP-White-Label')->get($url);
        if (! $response->successful()) {
            throw new RuntimeException("Falha ao baixar {$url}: HTTP {$response->status()}");
        }

        return (string) preg_replace('/^\xEF\xBB\xBF/', '', $response->body());
    }

    /**
     * @param  array<int,string>  $required
     * @return array<int, array<string,string>>
     */
    private function csv(string $file, array $required): array
    {
        $content = $this->content($file, '');
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $lines = array_values(array_filter(preg_split('/\r\n|\r|\n/', $content), fn ($l) => trim($l) !== ''));
        $header = array_map(fn ($h) => mb_strtolower(trim($h)), str_getcsv(array_shift($lines), ';'));
        if ($missing = array_diff($required, $header)) {
            throw new RuntimeException('Colunas ausentes no CSV: '.implode(', ', $missing));
        }

        return array_map(fn ($l) => array_combine($header, array_map('trim', array_pad(str_getcsv($l, ';'), count($header), ''))), $lines);
    }

    private function brDate(?string $value): ?string
    {
        return $value && preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $value, $m) ? "{$m[3]}-{$m[2]}-{$m[1]}" : null;
    }

    private function decimal(string $value): string
    {
        return $value === '' ? '0' : str_replace(',', '.', $value);
    }
}
