<?php

namespace App\Modules\Finance\Services;

use Illuminate\Validation\ValidationException;

/**
 * Lê extratos OFX (SGML 1.x ou XML 2.x), como os bancos brasileiros exportam.
 * Devolve período e transações: fitid, data, valor em centavos (+ crédito, − débito) e histórico.
 */
class OfxParser
{
    /** @return array{start: ?string, end: ?string, transactions: array<int, array{fitid: string, posted_at: string, amount_cents: int, memo: ?string}>} */
    public function parse(string $content): array
    {
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        if (stripos($content, '<OFX>') === false) {
            throw ValidationException::withMessages(['file' => 'Arquivo não parece ser um extrato OFX.']);
        }

        $transactions = [];
        preg_match_all('/<STMTTRN>(.*?)(?:<\/STMTTRN>|(?=<STMTTRN>)|(?=<\/BANKTRANLIST>))/is', $content, $blocks);
        foreach ($blocks[1] as $block) {
            $amount = $this->tag($block, 'TRNAMT');
            $date = $this->date($this->tag($block, 'DTPOSTED'));
            if ($amount === null || $date === null) {
                continue;
            }
            $value = str_replace(',', '.', $amount);
            $memo = trim(implode(' ', array_filter([$this->tag($block, 'NAME'), $this->tag($block, 'MEMO')])));
            $transactions[] = [
                'fitid' => $this->tag($block, 'FITID') ?? md5($date.$value.$memo),
                'posted_at' => $date,
                'amount_cents' => (int) round(((float) $value) * 100),
                'memo' => $memo !== '' ? mb_substr(html_entity_decode($memo), 0, 255) : null,
            ];
        }
        if ($transactions === []) {
            throw ValidationException::withMessages(['file' => 'Nenhuma transação encontrada no extrato.']);
        }

        return ['start' => $this->date($this->tag($content, 'DTSTART')), 'end' => $this->date($this->tag($content, 'DTEND')), 'transactions' => $transactions];
    }

    private function tag(string $text, string $tag): ?string
    {
        return preg_match("/<{$tag}>([^<\r\n]*)/i", $text, $m) ? (trim($m[1]) ?: null) : null;
    }

    private function date(?string $value): ?string
    {
        return $value && preg_match('/^(\d{4})(\d{2})(\d{2})/', $value, $m) ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
    }
}
