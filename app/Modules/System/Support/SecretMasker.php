<?php

namespace App\Modules\System\Support;

/**
 * Remove segredos de textos (logs) antes de enviá-los ao navegador.
 * Conservador de propósito: é melhor mascarar demais do que vazar uma credencial.
 */
class SecretMasker
{
    private const MASK = '[mascarado]';

    /** @var array<string, string> padrão => substituição */
    private const PATTERNS = [
        // Cabeçalhos Bearer/Basic (antes do padrão chave=valor, que pegaria só a palavra "Bearer")
        '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i' => '$1 '.self::MASK,
        // chave=valor / chave: valor / "chave":"valor" para nomes sensíveis
        '/(["\']?\b[\w.-]*(?:password|passwd|pwd|secret|token|api[_-]?key|apikey|access[_-]?key|private[_-]?key|authorization|cookie|session|credential|client[_-]?secret)[\w.-]*\b["\']?\s*[:=]>?\s*)("[^"]*"|\'[^\']*\'|[^\s,;&}\]]+)/i' => '$1'.self::MASK,
        // Credenciais embutidas em URLs: scheme://user:senha@host
        '#([a-z][a-z0-9+.-]*://[^:/\s@]+:)[^@\s/]+@#i' => '$1'.self::MASK.'@',
        // APP_KEY do Laravel
        '/base64:[A-Za-z0-9+\/]{30,}={0,2}/' => self::MASK,
        // JWTs
        '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}/' => self::MASK,
        // Tokens pessoais do Sanctum (id|token)
        '/\b\d+\|[A-Za-z0-9]{30,}\b/' => self::MASK,
        // Chaves privadas PEM
        '/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?-----END [A-Z ]*PRIVATE KEY-----/s' => self::MASK,
    ];

    public static function mask(string $text): string
    {
        foreach (self::PATTERNS as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        return $text;
    }
}
