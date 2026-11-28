# ADR 0005 – Multi-tenancy e White Label (Fase 3A)

**Hierarquia:** plataforma → revendedores → empresas (tenants) → filiais. Usuário de empresa tem `tenant_id` e herda o `reseller_id` da empresa; usuário de revendedor só tem `reseller_id`; administrador da plataforma (`is_platform_admin`) não tem nenhum dos dois.

**Contexto por requisição** (`App\Modules\Tenants\Support\TenantContext`, middleware `ResolveTenancy` em todo `/api`):
- revendedor pelo domínio (`Host`), só se o domínio estiver verificado e o revendedor ativo (função `erp_resolve_domain`, `SECURITY DEFINER`);
- empresa/revendedor do usuário autenticado;
- conta de outro revendedor no domínio → login recusado como credencial inválida e sessão existente → `403 DOMAIN_MISMATCH`;
- empresa ou revendedor suspenso → `403 ACCOUNT_SUSPENDED`.

**Isolamento em duas camadas:**
1. *Aplicação* — escopos globais do Eloquent (`BelongsToTenant`, `ResellerOwnedScope`, `TenantScope`, `ResellerScope`). Em HTTP sem usuário nada é visível; fila, agendador e artisan são código de sistema (sem filtro). Registro de outra empresa responde **404** (não revela que existe).
2. *Banco* — PostgreSQL RLS em `resellers`, `tenants`, `branches`, `domains`, `brands`, `audit_logs`, lendo `app.tenant_id`, `app.reseller_id`, `app.is_platform` (definidos pelo `TenantContext`). Sem variáveis, nada é visível. `domains`/`brands` têm leitura pública (hostname e identidade visual são públicos); escrita isolada.

**Papéis do banco:** o RLS não vale para superusuário nem para o dono das tabelas. Por isso:
- `DB_USERNAME` (dono) → conexão `pgsql_owner`: migrations e seeders (`php artisan migrate --database=pgsql_owner`);
- `DB_APP_USERNAME`/`DB_APP_PASSWORD` (papel restrito, ex. `erp_app`) → conexão padrão da aplicação. Criado por `php artisan erp:db:app-role` (idempotente; `NOSUPERUSER NOBYPASSRLS`, permissões de leitura/escrita e privilégios padrão para tabelas futuras).
- Sem `DB_APP_USERNAME` a aplicação usa o dono (RLS inativo, só a camada 1). **Produção exige o papel restrito.**
- Os testes conectam como dono; o RLS é testado com `SET LOCAL ROLE` para um papel restrito temporário (`tests/Feature/Tenancy/RowLevelSecurityTest`).

**Fora do RLS (isolados só na aplicação):** `users` (o login precisa achar o usuário antes de haver contexto), `roles`/`permissions` (papéis de sistema são globais), tokens e sessões.

**Limites** (null = sem limite): `resellers.max_tenants`, `tenants.max_users`, `tenants.max_branches` → `422 LIMIT_REACHED`. Só a plataforma altera limites de revendedor; só revendedor/plataforma alteram status e limites de empresa. O limite de usuários é aplicado no próprio modelo `User` (vale para qualquer caminho de criação).

**White Label:** marca por revendedor (nome, e-mail de suporte, tema padrão, cores `accent`/`accent_hover`/`accent_fg`/`accent_soft` em `#RRGGBB` com contraste mínimo 4,5:1 entre `accent` e `accent_fg`, logotipo e favicon PNG/JPG/WebP até 1 MB — SVG recusado). A marca é só visual: não altera permissões nem regras de segurança. `GET /api/v1/brand` (público) devolve a marca do domínio acessado.

**Regra para módulos novos:** toda tabela com dados de empresa leva `tenant_id`, o modelo usa `BelongsToTenant` e a migration cria a política de RLS correspondente, com teste de isolamento.
