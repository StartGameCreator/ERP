<?php

namespace App\Modules\MasterData\Services;

use App\Modules\MasterData\Models\Category;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Models\Unit;
use App\Modules\MasterData\Support\Br;
use App\Modules\MasterData\Support\PersonRules;
use App\Modules\MasterData\Support\ProductRules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

/**
 * Importação de pessoas e produtos por CSV (modelo baixável). Tudo ou nada: com qualquer
 * erro, nada é gravado e o relatório aponta linha, coluna e motivo. Mesmas regras da API.
 */
class CsvImport
{
    public const MAX_ROWS = 5000;

    /** Colunas do modelo (cabeçalho em português) → exemplo de linha. */
    public const COLUMNS = [
        'people' => [
            'tipo' => 'J', 'nome' => 'Padaria Sol LTDA', 'nome_fantasia' => 'Padaria Sol', 'cpf_cnpj' => '11.222.333/0001-81',
            'inscricao_estadual' => '', 'papeis' => 'cliente,fornecedor', 'email' => 'contato@padariasol.com.br', 'telefone' => '(11) 3333-4444',
            'cep' => '01310-100', 'logradouro' => 'Av. Paulista', 'numero' => '1000', 'complemento' => '', 'bairro' => 'Bela Vista', 'cidade' => 'São Paulo', 'uf' => 'SP',
        ],
        'products' => [
            'tipo' => 'produto', 'codigo' => 'PAO-001', 'nome' => 'Pão francês', 'unidade' => 'KG', 'categoria' => 'Padaria',
            'codigo_barras' => '7891234567895', 'ncm' => '19059090', 'cest' => '', 'origem' => '0', 'custo' => '8,50', 'preco' => '15,90',
        ],
    ];

    private const ROLES = ['cliente' => 'customer', 'fornecedor' => 'supplier', 'transportadora' => 'carrier'];

    public function template(string $entity): string
    {
        $columns = self::COLUMNS[$entity] ?? throw new InvalidArgumentException('Tipo de importação inválido.');

        return "\u{FEFF}".implode(';', array_keys($columns))."\n".implode(';', array_values($columns))."\n";
    }

    /**
     * Valida o arquivo e, se $commit e sem erros, grava tudo numa transação.
     *
     * @return array{total: int, valid: int, imported: int, errors: array<int, array{line: int, column: string, message: string}>}
     */
    public function run(string $entity, UploadedFile $file, bool $commit): array
    {
        [$rows, $errors] = $this->read($file, array_keys(self::COLUMNS[$entity]));
        $payloads = [];
        $seen = [];
        $context = $entity === 'products' ? $this->productContext() : [];

        foreach ($rows as $line => $row) {
            [$payload, $rowErrors] = $entity === 'people' ? $this->person($row) : $this->product($row, $context);
            $key = $entity === 'people' ? ($payload['document'] ?? null) : mb_strtolower((string) ($payload['code'] ?? ''));
            if ($key && isset($seen[$key])) {
                $rowErrors[] = ['column' => $entity === 'people' ? 'cpf_cnpj' : 'codigo', 'message' => "Repetido no arquivo (linha {$seen[$key]})."];
            }
            if ($key) {
                $seen[$key] ??= $line;
            }
            foreach ($rowErrors as $error) {
                $errors[] = ['line' => $line] + $error;
            }
            if ($rowErrors === []) {
                $payloads[] = $payload;
            }
        }

        $imported = 0;
        if ($commit && $errors === [] && $payloads !== []) {
            DB::transaction(function () use ($entity, $payloads, $context, &$imported) {
                foreach ($payloads as $payload) {
                    if ($entity === 'products' && isset($payload['_category'])) {
                        $payload['category_id'] = $this->categoryId($payload['_category'], $context);
                    }
                    unset($payload['_category']);
                    ($entity === 'people' ? Person::class : Product::class)::create($payload);
                    $imported++;
                }
            });
        }

        return ['total' => count($rows), 'valid' => count($payloads), 'imported' => $imported, 'errors' => array_slice($errors, 0, 500)];
    }

    /**
     * @param  array<int,string>  $expected
     * @return array{0: array<int, array<string,string>>, 1: array<int, array{line:int, column:string, message:string}>}
     */
    private function read(UploadedFile $file, array $expected): array
    {
        $content = (string) file_get_contents($file->getRealPath());
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252'); // CSV salvo pelo Excel em português
        }
        $lines = preg_split('/\r\n|\r|\n/', trim($content));
        $delimiter = substr_count($lines[0] ?? '', ';') >= substr_count($lines[0] ?? '', ',') ? ';' : ',';
        $header = array_map(fn ($h) => mb_strtolower(trim($h)), str_getcsv(array_shift($lines) ?? '', $delimiter));

        $missing = array_diff($expected, $header);
        if ($missing !== []) {
            return [[], [['line' => 1, 'column' => implode(', ', $missing), 'message' => 'Colunas ausentes no cabeçalho. Use o modelo.']]];
        }
        if (count($lines) > self::MAX_ROWS) {
            return [[], [['line' => 1, 'column' => '', 'message' => 'Máximo de '.self::MAX_ROWS.' linhas por arquivo.']]];
        }

        $rows = [];
        foreach ($lines as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $values = str_getcsv($line, $delimiter);
            $rows[$i + 2] = array_combine($header, array_pad(array_slice($values, 0, count($header)), count($header), ''));
        }

        return [array_map(fn ($r) => array_map('trim', $r), $rows), []];
    }

    /** @return array{0: array<string,mixed>, 1: array<int, array{column:string, message:string}>} */
    private function person(array $row): array
    {
        $roles = array_filter(array_map(fn ($r) => self::ROLES[mb_strtolower(trim($r))] ?? 'invalid:'.$r, explode(',', $row['papeis'])), fn ($r) => $r !== 'invalid:');
        $data = PersonRules::normalize([
            'kind' => match (mb_strtoupper($row['tipo'])) {
                'F' => 'individual', 'J' => 'company', default => $row['tipo']
            },
            'name' => $row['nome'], 'trade_name' => $row['nome_fantasia'] ?: null, 'document' => $row['cpf_cnpj'],
            'state_registration' => $row['inscricao_estadual'] ?: null, 'roles' => array_values($roles),
            'email' => $row['email'] ?: null, 'phone' => $row['telefone'] ?: null, 'zip' => $row['cep'],
            'street' => $row['logradouro'] ?: null, 'number' => $row['numero'] ?: null, 'complement' => $row['complemento'] ?: null,
            'district' => $row['bairro'] ?: null, 'city' => $row['cidade'] ?: null, 'state' => $row['uf'] ?: null,
        ]);

        return $this->validate($data, PersonRules::rules($data['kind'] ?? null, null, $data['state'] ?? null), [
            'kind' => 'tipo', 'name' => 'nome', 'document' => 'cpf_cnpj', 'roles' => 'papeis', 'zip' => 'cep', 'state' => 'uf', 'email' => 'email',
        ]);
    }

    /** @return array{0: array<string,mixed>, 1: array<int, array{column:string, message:string}>} */
    private function product(array $row, array $context): array
    {
        $errors = [];
        $cost = Br::moneyToCents($row['custo']);
        $price = Br::moneyToCents($row['preco']);
        $unitId = $context['units'][mb_strtoupper($row['unidade'])] ?? null;
        if ($unitId === null) {
            $errors[] = ['column' => 'unidade', 'message' => "Unidade \"{$row['unidade']}\" não cadastrada."];
        }
        if ($cost === false) {
            $errors[] = ['column' => 'custo', 'message' => 'Valor inválido (use 12,50).'];
        }
        if ($price === false || $price === null) {
            $errors[] = ['column' => 'preco', 'message' => 'Informe o preço (use 12,50).'];
        }

        $data = ProductRules::normalize([
            'type' => match (mb_strtolower($row['tipo'])) {
                'produto' => 'product', 'servico', 'serviço' => 'service', default => $row['tipo']
            },
            'code' => $row['codigo'], 'name' => $row['nome'], 'unit_id' => $unitId ?? '00000000-0000-0000-0000-000000000000',
            'barcode' => $row['codigo_barras'] ?: null, 'ncm' => $row['ncm'] ?: null, 'cest' => $row['cest'] ?: null,
            'origin' => $row['origem'] === '' ? 0 : $row['origem'], 'cost_cents' => $cost === false ? null : $cost, 'price_cents' => $price === false || $price === null ? 0 : $price,
        ]);
        [$payload, $ruleErrors] = $this->validate($data, array_diff_key(ProductRules::rules(), ['unit_id' => 1, 'category_id' => 1]), [
            'type' => 'tipo', 'code' => 'codigo', 'name' => 'nome', 'barcode' => 'codigo_barras', 'ncm' => 'ncm', 'cest' => 'cest', 'origin' => 'origem',
        ]);
        $payload['unit_id'] = $unitId;
        if ($row['categoria'] !== '') {
            $payload['_category'] = $row['categoria'];
        }

        return [$payload, array_merge($errors, $ruleErrors)];
    }

    /**
     * @param  array<string,string>  $columns  campo → coluna do CSV
     * @return array{0: array<string,mixed>, 1: array<int, array{column:string, message:string}>}
     */
    private function validate(array $data, array $rules, array $columns): array
    {
        $validator = Validator::make($data, $rules);
        $errors = [];
        foreach ($validator->errors()->messages() as $field => $messages) {
            $errors[] = ['column' => $columns[explode('.', $field)[0]] ?? $field, 'message' => $messages[0]];
        }

        return [$validator->errors()->isEmpty() ? $validator->validated() : $data, $errors];
    }

    /** @return array{units: array<string,string>, categories: array<string,string>} */
    private function productContext(): array
    {
        return [
            'units' => Unit::query()->where('active', true)->pluck('id', 'code')->mapWithKeys(fn ($id, $code) => [mb_strtoupper($code) => $id])->all(),
            'categories' => Category::query()->whereNull('parent_id')->pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [mb_strtolower($name) => $id])->all(),
        ];
    }

    /** Categoria pelo nome; criada se ainda não existir. */
    private function categoryId(string $name, array &$context): string
    {
        $key = mb_strtolower($name);

        return $context['categories'][$key] ??= Category::create(['name' => $name])->id;
    }
}
