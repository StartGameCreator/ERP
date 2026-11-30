# Guia de desenvolvimento

Como o código está organizado e o que seguir ao mexer nele. As decisões de arquitetura estão em
`docs/decisions/` (ADRs); leia a do módulo antes de alterá-lo.

## Organização

- **Back-end Laravel 13 (PHP 8.4) na raiz** (ADR 0001).
  - Cada domínio é um módulo em `app/Modules/<Módulo>/`, com `Models`, `Services`, `Http/Controllers`, `routes.php`
    e, às vezes, `Notifications`, `Jobs` e `Support`.
  - As rotas de cada módulo são registradas em `routes/api.php`, sob `/api/v1`.
- **Front-end React + TypeScript + Vite + Tailwind** em `frontend/`:
  - `src/features/<área>/api.ts`: chamadas tipadas à API;
  - `src/pages/<área>/`: telas, com o teste ao lado (`*.test.tsx`);
  - `src/components/ui/`: componentes base;
  - menu em `src/components/layout/nav.ts`, rotas em `src/router.tsx`.
- **Apps instaláveis** (SEUPOS `/pdv`, garçom `/garcom`, SEUPDV `/caixa`): são PWAs do mesmo front-end (ADR 0028),
  com manifestos em `frontend/public/apps/*` e service worker em `frontend/public/sw.js`.
- **Comandos** em `app/Console/Commands` (prefixo `erp:`); agendamentos em `routes/console.php`.

## Regras que não podem faltar

1. **Multiempresa e RLS** (ADR 0005, Fase 3).
   - Toda tabela de negócio tem `tenant_id`, o modelo usa `BelongsToTenant` e a migration cria a política RLS (copie
     o bloco `$rule` de uma migration recente).
   - Para cada tabela nova, inclua um teste `*RowLevelSecurityTest` (SQL direto com papel restrito).
2. **Permissão em toda rota** (`permission:modulo.acao`) e módulo do plano (`module:<codigo>`).
   - Permissões novas entram em `database/seeders/RolesAndPermissionsSeeder.php`, nos papéis adequados.
   - O `SecurityPolicyTest` falha se uma rota ficar sem login ou sem permissão.
3. **Dinheiro em centavos** (inteiros); quantidades com `bcmath` (`Quantity`).
4. **Migrations rodam como dono das tabelas**: `php artisan migrate --database=pgsql_owner`.
5. **Integrações externas atrás de interface**, com simulação nos testes:
   - SEFAZ (`SefazClient` → `FakeSefaz`);
   - NFS-e (`NfseClient` → `FakeNfse`);
   - Mercado Pago (`PaymentGateway` → `FakePaymentGateway`).
6. **Dado pessoal e de saúde**: o mínimo necessário; campos sensíveis com cast `encrypted`; nada sensível em log ou
   na auditoria (ADR 0029).
7. **Sem dependência nova** (Composer/npm) sem aprovação do responsável pelo produto.
8. **Texto na tela e mensagens de erro em português claro**; código, nomes e commits seguem o padrão existente.

## Testes e qualidade

| O quê | Comando |
|---|---|
| Back-end, só uma área (no host) | `php artisan test --compact tests/Feature/<Área>` |
| Back-end completo, inclusive NF-e (precisa das extensões soap/gd do contêiner) | `bash scripts/testar-no-docker.sh` |
| Front-end | `docker exec erp_web sh -c "cd /app && npx tsc -b --noEmit && npx oxlint src && npx vitest run"` |
| Formatação PHP | `vendor/bin/pint --dirty --format agent` |
| OpenAPI | `php artisan erp:openapi` (gera `docs/api/openapi.generated.yaml`) |
| Dicionário de dados | `php artisan erp:docs:data-dictionary` |

- Os testes de back-end usam o banco `erp_test` (há uma trava contra rodar em outro).
- Use os factories e os cenários de `tests/Concerns` (`TradeScenario`, `TenancyHelpers`).
- Erros de validação vêm no envelope `{success:false,error:{details}}`; nos testes,
  `assertJsonValidationErrors([...], 'error.details')`.

## Fluxo de trabalho

- Uma fase ou etapa por commit, no branch de trabalho, com ADR e o `docs/CHECKLIST-MESTRE.md` atualizados.
- Antes do commit: Pint, front-end (tsc, oxlint, vitest) e a suíte do back-end verdes.
- Mudou código da fila ou do agendador? `docker restart erp_queue erp_scheduler`.
