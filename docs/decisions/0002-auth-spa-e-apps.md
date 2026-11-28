# ADR 0002 – Autenticação
SPA: sessão por cookie (Sanctum stateful) com CSRF. Apps: token pessoal Bearer por dispositivo (30 dias). MFA por TOTP; login devolve MFA_REQUIRED e o cliente reenvia com `mfa_code`. Limite: 5 falhas por e-mail+IP/min.
