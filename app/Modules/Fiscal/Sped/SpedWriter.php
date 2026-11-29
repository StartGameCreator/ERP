<?php

namespace App\Modules\Fiscal\Sped;

use RuntimeException;

/**
 * Monta um arquivo SPED: uma linha por registro, "|REG|campo|campo|...|", na ordem dos blocos.
 * - Recusa registro desconhecido ou com número de campos diferente do leiaute.
 * - Checa campos obrigatórios (marcados com "*" no leiaute) e anota no relatório (não aborta: o PVA dá a palavra final).
 * - Fecha cada bloco com o registro x990 e monta o bloco 9 (contagem por registro) sozinho.
 * Formatos: valores com vírgula decimal, datas DDMMAAAA, sem "|" nem quebras dentro dos campos.
 */
final class SpedWriter
{
    /** @var list<array{0: string, 1: list<string>}> */
    private array $lines = [];

    /** @var list<string> */
    public array $errors = [];

    /** @var array<string, list<string>> */
    private array $layout;

    public function __construct(public readonly string $kind)
    {
        $this->layout = Layouts::for($kind);
    }

    /** @param  list<string|int|null>  $fields */
    public function add(string $reg, array $fields): void
    {
        $spec = $this->layout[$reg] ?? throw new RuntimeException("Registro {$reg} não está no leiaute de {$this->kind}.");
        if (count($fields) !== count($spec)) {
            throw new RuntimeException("Registro {$reg}: ".count($fields).' campos informados, o leiaute pede '.count($spec).'.');
        }
        $clean = [];
        foreach (array_values($fields) as $i => $value) {
            $text = trim(str_replace(['|', "\r", "\n"], ' ', (string) ($value ?? '')));
            if ($text === '' && str_starts_with($spec[$i], '*')) {
                $this->errors[] = "Registro {$reg}: campo ".ltrim($spec[$i], '*').' obrigatório está vazio.';
            }
            $clean[] = $text;
        }
        $this->lines[] = [$reg, $clean];
    }

    /** Fecha o bloco: x990 com o total de linhas do bloco (inclusive a abertura e o próprio x990). */
    public function closeBlock(string $block): void
    {
        $count = count(array_filter($this->lines, fn ($l) => $l[0][0] === $block)) + 1;
        $this->add("{$block}990", [$count]);
    }

    /** Bloco 9 e o texto final (linhas terminadas em CRLF). */
    public function finish(): string
    {
        $counts = [];
        foreach ($this->lines as [$reg]) {
            $counts[$reg] = ($counts[$reg] ?? 0) + 1;
        }
        $this->add('9001', ['0']);
        $nineRegs = array_keys($counts);
        // 9900 lista também 9001, 9900, 9990 e 9999.
        $extra = ['9001' => 1, '9990' => 1, '9999' => 1];
        $total9900 = count($nineRegs) + count($extra) + 1; // +1: a própria linha 9900 do 9900
        foreach ($counts as $reg => $n) {
            $this->add('9900', [$reg, $n]);
        }
        foreach ($extra as $reg => $n) {
            $this->add('9900', [$reg, $n]);
        }
        $this->add('9900', ['9900', $total9900]);
        $block9 = count(array_filter($this->lines, fn ($l) => $l[0][0] === '9')) + 2; // + 9990 + 9999
        $this->add('9990', [$block9]);
        $this->add('9999', [count($this->lines) + 1]);

        return implode('', array_map(fn ($l) => '|'.$l[0].'|'.implode('|', $l[1])."|\r\n", $this->lines));
    }

    public function count(): int
    {
        return count($this->lines);
    }

    public static function money(?int $cents): string
    {
        if ($cents === null) {
            return '';
        }
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);

        return $sign.intdiv($cents, 100).','.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function rate(?string $rate, int $decimals = 2): string
    {
        return $rate === null || $rate === '' ? '' : str_replace('.', ',', number_format((float) $rate, $decimals, '.', ''));
    }

    public static function qty(string $quantity, int $decimals = 5): string
    {
        return str_replace('.', ',', rtrim(rtrim(bcadd($quantity, '0', $decimals), '0'), '.') ?: '0');
    }

    public static function date(?\DateTimeInterface $date): string
    {
        return $date?->format('dmY') ?? '';
    }

    public static function digits(?string $value): string
    {
        return preg_replace('/\D/', '', (string) $value);
    }
}
