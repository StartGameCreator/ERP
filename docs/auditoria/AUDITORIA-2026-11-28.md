# Auditoria do projeto ERP SaaS White Label — 28/11/2026

> A auditoria foi **somente leitura**. Nenhum código foi alterado, nada foi instalado e nada foi commitado. Este arquivo é a única coisa criada.
> Servidor: Debian 13, usuário `elvis`, que está no grupo `docker`.

## Nota geral: 6/10

A base de código das Fases 2A e 2B está bem organizada e coberta por testes: 34 testes no backend e 28 no frontend. Ela não pôde ser validada neste servidor. O ambiente local ainda **não está no ar**: o banco está vazio, o contêiner `erp_api` está em loop de reinício, o frontend não tem `node_modules` e o Node é antigo demais. A pendência mais séria é de processo, não de código: o histórico Git foi perdido e há trabalho importante ainda não commitado.

---

## 1. Estado das fases

| Fase | Diz o `docs/CHECKLIST.md` | O que existe de fato | Status real |
|---|---|---|---|
| 1 – Ambiente | Concluída (23/23) | Há scripts 00–03 e `docker-compose.yml`. Postgres, Redis e RabbitMQ estão rodando e saudáveis. | **Pronta**, mas foi validada em outro servidor, já que o README cita `/opt/projetos/erp-white-label`. |
| 2A – Backend (fundação) | Concluída (34 testes passando) | Módulos Identity, Tenants, Audit e Shared, 14 migrations, 21 rotas `/api/v1` e 34 testes. A contagem confere. | **Código pronto; não verificado aqui.** O banco `erp_test` não existe e o `erp_dev` não tem nenhuma migration aplicada. |
| 2B – Frontend | Itens marcados; "validado no servidor" pendente | Todas as telas e componentes listados existem, com 8 arquivos e 28 testes. | **Parcial.** O build e os testes nunca foram confirmados, e o teste visual em navegador real e a tradução das mensagens continuam pendentes. |
| 2C – RabbitMQ como fila | Não consta no checklist | Mencionada em `docker-compose.app.yml` e no ADR 0003. `QUEUE_CONNECTION=redis` | **Não iniciada** |
| 3 – Escopo por tenant / RLS | Mencionada em `docs/modules/fundacao.md` | Não existe | **Faltando** |
| Apps (`apps/seupdv`, `seupos`, `seupos-food`) e `mobile/` | Fases futuras | Só as pastas. `mobile/` está vazia. | Futuro |

Pastas de documentação vazias: `docs/database`, `docs/deployment`, `docs/integrations` e `docs/security`. O arquivo `docs/api/openapi.yaml` tem só 51 linhas e provavelmente não cobre as 21 rotas.

## 2. Backend

- **Versões:** Laravel 13.42, PHP 8.4.28 local e na imagem, Sanctum 4 e google2fa 9.
- **Módulos (`app/Modules`):**
  - **Identity:** login por sessão SPA e por token, MFA com TOTP, e-mail verificado, recuperação e troca de senha, dispositivos (tokens), perfil e notificações. Models Role, Permission e UserProfile.
  - **Tenants:** models Reseller, Tenant, Branch, Domain e Brand. **Não há controllers nem rotas**; a parte de tenants é só esquema.
  - **Audit:** trait `Auditable`, `AuditService` e listagem `GET audit-logs` protegida por `permission:audit.view`.
  - **Shared:** `ApiResponse`, tratamento de exceções, `AssignRequestId` e `RequirePermission`.
- **Rotas:** 21 rotas em `/api/v1`, com throttle nas rotas públicas. `routes/web.php` só tem a welcome.
- **Migrations:** 14. Uma delas, `000006_rebuild_identity_tables_with_uuid`, recria as tabelas de identidade com UUID. Isso funciona com o banco vazio, mas é perigoso se já houver dados.
- **Seeders:** `RolesAndPermissionsSeeder`. Comando `erp:create-admin` para criar o administrador da plataforma.
- **Testes:** 34 métodos, 32 úteis e 2 `ExampleTest`. **`php artisan test` não foi executado.** O `phpunit.xml` força `DB_DATABASE=erp_test` em PostgreSQL e esse banco não existe; para rodar seria preciso criá-lo, o que é uma alteração. Os testes usam `RefreshDatabase`, o que é seguro porque apontam para `erp_test` e não para `erp_dev`.
- `php artisan migrate:status` retorna "Migration table not found": **o banco `erp_dev` está vazio.**

## 3. Frontend

- **Stack:** React 19, TypeScript ~7.0, Vite 8, Tailwind 4, React Query 5, Zustand, RHF + Zod, Vitest 5 e oxlint.
- **Telas:** Login (com MFA), Esqueci a senha, Redefinir senha, E-mail verificado, Dashboard, Perfil (formulário, senha, MFA, dispositivos), Configurações, Auditoria e 404.
- **Componentes:** todos os listados no checklist, além de `BrandLogo` e `lib/brand.ts`, que são novos e não estão commitados.
- **Lint, typecheck, build e testes: não executados.** `frontend/node_modules` não existe, e rodar exigiria `npm install`.
- **Node local v20.19.2 e npm 9.2.** O próprio `04-preparar-ambiente.sh` avisa que o Vitest 5 pede Node 22 ou mais. TS 7 e Vite 8 provavelmente também. **No host, os testes e o build do frontend devem falhar com o Node 20.** Na imagem Docker (`node:24`) não há esse problema.
- O `vite.config.ts`, alterado e não commitado, agora aceita `VITE_PORT`, `VITE_HOST` e `VITE_PROXY_TARGET`. O proxy de `/api` e `/sanctum` mantém a mesma origem para os cookies do Sanctum, o que está correto.

## 4. Infra / Docker

**Infraestrutura (`docker-compose.yml`):** Postgres 17 em 5433, Redis 7 em 6380 e RabbitMQ 4 em 5672/15672. Tudo está publicado só em 127.0.0.1, rodando e *healthy*.

**Aplicação (`docker-compose.app.yml`, não commitado):** `api` em 8003, `queue`, `scheduler` e `web` em 5174.

**Problema crítico encontrado:** o `erp_api` está em `Restarting (126)` e o log mostra:
```
/bin/bash: /usr/local/bin/erp-entrypoint: Permission denied
```
- **Causa:** os arquivos novos foram gravados com permissão `600` (`-rw-------`). Isso vale para `infrastructure/docker/*/entrypoint.sh`, `Dockerfile`, `docker-compose.app.yml`, `scripts/04-preparar-ambiente.sh`, `scripts/docker-*.sh`, `iniciar.sh`, `parar.sh` e as pastas `infrastructure/docker/*` (`700`).
- O `COPY` leva o arquivo para a imagem como root com modo 600. O `chmod +x` o transforma em 711, ou seja, executável mas **sem leitura** para outros usuários. O contêiner roda como UID 1000, e o bash precisa *ler* o script. O resultado é o erro 126.
- O `web`, com `erp-web-entrypoint`, terá o mesmo problema.
- **Correção sugerida** (não aplicada): `chmod +x` ou `chmod 755` nos `entrypoint.sh` e nos scripts, `chmod 644` nos Dockerfiles e no compose, e `chmod 755` nas pastas, ou `RUN chmod 755` no Dockerfile. Depois disso, `docker-subir.sh --rebuild`.

**Scripts:**
- `iniciar.sh` e `parar.sh` na raiz viraram atalhos para `scripts/`. `scripts/iniciar.sh` sobe a infra, roda `php artisan serve` em 8001 e o Vite em 5173.
- `scripts/iniciar.sh` **modifica arquivos a cada execução**: faz `sed -i` no `.env` (APP_URL) e no `vite.config.ts` (`8000` → `8001`). Esse segundo `sed` é frágil, porque pode trocar qualquer "8000" que apareça no arquivo.
- O mesmo script esconde a saída do `migrate` (`>/dev/null 2>&1`). Se a migration falhar, ninguém vê.
- `04-preparar-ambiente.sh`, `docker-subir.sh` e `docker-parar.sh` estão sem permissão de execução. Funcionam com `bash script.sh`, mas não com `./script.sh`.

## 5. Segurança

| Item | Situação |
|---|---|
| `.env` e `.env.bak-*` no `.gitignore` | ✅ Ignorados pelas regras `.env`, `.env.*` e `*.bak-*`. Em `git ls-files` só aparece o `.env.example`. **Nenhum segredo versionado.** |
| Permissões do `.env` | ✅ `600` |
| `APP_KEY` | ✅ Preenchida |
| Senhas de banco, Redis e RabbitMQ | ✅ Definidas no `.env`, sem valores `TROCAR_ME` |
| Backups `.env.bak-*` na raiz | ⚠️ São cópias de segredos fora do Git. Convém apagar ou mover depois de confirmar que não são necessárias. |
| Portas | ✅ Tudo em 127.0.0.1. Só a porta 22 (SSH) e a 80 de outro serviço ficam expostas. |
| Autenticação | ✅ Sanctum (SPA por cookie e token para apps), throttle nas rotas públicas e limite por e-mail+IP no `LoginService` |
| 2FA | ✅ TOTP com setup, confirm e disable, e throttle no confirm e no disable. Testado em `MfaTest`. |
| Permissões (RBAC) | ✅ Middleware `permission:` com roles e permissions. ⚠️ `is_platform_admin` ignora todas as verificações, o que é esperado mas deve ser auditado. ⚠️ Só uma rota usa `permission:`. |
| Multi-tenant | ⚠️ **Sem isolamento automático.** O filtro por `tenant_id` é manual (por exemplo, em `AuditLogController`). Não há global scope nem RLS; isso ficou para a Fase 3. Todo módulo novo corre risco de vazar dados entre tenants até lá. |
| CORS | ✅ `allowed_origins` = `FRONTEND_URL` com `supports_credentials`. ⚠️ No modo Docker o front fica em 5174, mas `FRONTEND_URL` vem sobrescrito pelo compose, então está ok. |
| `APP_DEBUG=true` | Normal para o ambiente local. Não pode ir para produção. |

## 6. Git

- **Há só 1 commit** (`666166b`) e o histórico anterior foi perdido. **Não há nenhum remoto configurado** (`git remote -v` vazio), e sem backup remoto um novo problema no disco perde tudo. Prioridade alta: criar o repositório remoto e dar push.
- **Mudanças não commitadas:**
  - Identidade visual: `index.html`, `index.css`, `Sidebar`, `AuthLayout`, `BrandLogo.tsx`, `lib/brand.ts`, favicons e `public/brand/`.
  - Modo Docker da aplicação: `docker-compose.app.yml`, `infrastructure/docker/` e `scripts/docker-*.sh`.
  - `04-preparar-ambiente.sh`, `docs/guias/` e os atalhos `iniciar.sh`/`parar.sh`.
- **Riscos:**
  - Perder esse trabalho.
  - Commitar arquivos com modo 600. O Git só guarda o bit de execução, então os scripts ficariam sem `+x`.
  - O arquivo `Claude outputs/` está na raiz sem regra no `.gitignore` e pode ser commitado por engano.
  - `database/database.sqlite` parece sobra do esqueleto, já que o banco usado é Postgres.

## 7. Dívidas técnicas e inconsistências

1. O **README fala em `backend/`**, mas o Laravel está na raiz. O `.gitignore` também tem regras `/backend/...` que não servem para nada, e o `scripts/iniciar.sh` trata os dois casos.
2. O README cita `/opt/projetos/erp-white-label` e o fluxo 01→02→03. O fluxo atual é o `04-preparar-ambiente.sh`, e o README não o menciona.
3. Os modos "direto na máquina" (8001/5173) e "Docker" (8003/5174) usam o **mesmo banco**. Isso confunde, e rodar os dois ao mesmo tempo também roda dois workers.
4. O Node local (20) é incompatível com o toolchain do frontend (Vitest 5, que pede Node 22 ou mais).
5. O módulo Tenants não tem API (CRUD de revendedores, tenants, filiais, domínios e marcas).
6. O `openapi.yaml` está incompleto, e as pastas `docs/database`, `docs/deployment`, `docs/integrations` e `docs/security` estão vazias.
7. Os `ExampleTest` padrão do Laravel continuam no projeto, e há sobras como `relatorio-fase1.txt` vazio, `.phpunit.result.cache` e `diagnostico.sh` duplicado em `scripts/00-diagnostico.sh`.
8. As mensagens de validação do backend ainda não têm tradução pt-BR, como já registra a doc.
9. O `CLAUDE.md` e o `AGENTS.md` são o bootstrap genérico do Laravel Boost, ainda não instalado. Não descrevem o projeto.
10. As permissões de arquivo inconsistentes (600/700) indicam que os arquivos vieram de um processo com umask restritivo, talvez a cópia do pen drive ou de "Claude outputs".

---

## 8. Prontidão para primeira execução local

### Pré-requisitos na máquina

| Item | Versão encontrada | Situação |
|---|---|---|
| PHP | 8.4.28 | ✅ |
| Extensões PHP | pdo_pgsql, redis, sockets, mbstring, bcmath, intl, xml, zip, curl, pcntl, sodium, opcache | ✅ Todas as exigidas |
| Composer | 2.8.8 | ✅ |
| Node / npm | v20.19.2 / 9.2.0 | ❌ **Antigo.** É preciso Node 22.12 ou mais; o próprio script recomenda nvm. |
| Docker / Compose | 26.1.5 / 2.26.1 | ✅ O usuário está no grupo `docker` |
| PostgreSQL no host | 17.12, escutando em 127.0.0.1:5432 | ℹ️ Não é usado pelo projeto (o Docker usa 5433). Não há conflito. |
| Redis no host | 8.0.2, escutando em 127.0.0.1:6379 | ℹ️ Não é usado (o Docker usa 6380). Não há conflito. |

### Dependências
- `vendor/`: ✅ presente.
- `frontend/node_modules/`: ❌ ausente.

### `.env`
- ✅ Existe, com `APP_KEY` gerada e senhas definidas.
- ✅ É coerente com o `docker-compose.yml` para o modo host: `DB_HOST=127.0.0.1`/`DB_PORT=5433`, `REDIS_PORT=6380`, `RABBITMQ_PORT=5672` e vhost `erp`. No modo Docker, o `docker-compose.app.yml` sobrescreve host e porta.
- ⚠️ `CACHE_STORE`, `SESSION_DRIVER` e `QUEUE_CONNECTION` usam `redis`. Se o Redis cair, a API inteira para de funcionar, inclusive o login.

### Portas
| Porta | Uso | Situação |
|---|---|---|
| 5433, 6380, 5672, 15672 | Infra do ERP (Docker) | Já em uso pelos contêineres do ERP ✅ |
| 8001, 5173 (modo host) | API e Vite | ✅ Livres |
| 8003, 5174 (modo Docker) | API e Vite | ✅ Livres |
| 8088, 8089, 3306, 80 | Outros projetos (loja-stage, loja-definitiva, mysql) | Sem conflito |

### O que aconteceria hoje
- **`bash iniciar.sh` (modo host):**
  - A infra já está de pé.
  - O `migrate` rodaria e criaria as tabelas no `erp_dev`. A saída fica escondida, então não dá para confirmar o resultado.
  - A API subiria em 8001.
  - `npm install` com Node 20 instala, mas o `npm run dev` do Vite 8 provavelmente falha. Os avisos ficam em `.run/web.log`.
  - O script também reescreve `.env` e `vite.config.ts` com `sed`.
- **`bash scripts/docker-subir.sh` (modo Docker):** o `erp_api` continua em loop com erro 126 por causa da permissão do entrypoint. O `queue`, o `scheduler` e o `web` dependem da API saudável e **nunca sobem**.

### Checklist para colocar o sistema no ar, na ordem
1. [x] PHP 8.4 + extensões, Composer, Docker e Compose instalados
2. [x] `.env` criado, com `APP_KEY` e senhas
3. [x] `vendor/` instalado
4. [x] Infra Docker no ar (Postgres, Redis e RabbitMQ *healthy*)
5. [ ] **Commitar e enviar para um remoto** o trabalho atual, antes de mexer em mais nada
6. [ ] Corrigir permissões: `chmod 755` em `infrastructure/docker infrastructure/docker/*` e nos `entrypoint.sh`/`scripts/*.sh`, e `chmod 644` nos Dockerfiles e no compose
7. [ ] Escolher **um** modo de execução (recomendação: Docker, que já traz o Node 24 e evita atualizar o Node do host)
8. [ ] Rodar `bash scripts/04-preparar-ambiente.sh`, que cria `erp_test`, roda migrations e seeder e faz `npm install`. Antes disso, atualizar o Node do host para 22 ou mais (nvm) se for usar o modo host.
9. [ ] Modo Docker: `bash scripts/docker-subir.sh --rebuild` e conferir `docker logs erp_api`
10. [ ] Conferir `php artisan migrate:status` (14 migrations) e o seeder de permissões
11. [ ] Criar o administrador: `php artisan erp:create-admin seu@email.com`
12. [ ] Rodar os testes do backend (espera-se 34 verdes) e do frontend (`npm test`, `npm run build`, `npm run lint`)
13. [ ] Abrir `http://localhost:5174` (Docker) ou `5173` (host) e testar login, MFA, perfil e auditoria
14. [ ] Marcar a validação da Fase 2B no `docs/CHECKLIST.md`

---

## 9. Próximos passos priorizados

**Alta**
1. Commitar as mudanças pendentes e configurar um repositório remoto com push, porque o histórico já se perdeu uma vez.
2. Corrigir as permissões dos arquivos Docker e dos scripts. Isso desbloqueia o `erp_api` e o modo Docker.
3. Rodar o `04-preparar-ambiente.sh` (banco `erp_test`, migrations e seeder) e validar os 34 testes do backend.
4. Resolver o Node: usar o modo Docker ou instalar Node 22+/24 via nvm. Depois validar o build e os testes do frontend e fechar a Fase 2B.
5. Antes de criar qualquer módulo de negócio, definir o isolamento multi-tenant (global scope ou RLS, da Fase 3), para não criar endpoints que vazem dados entre tenants.

**Média**
6. Atualizar o README: código na raiz, fluxo `04-preparar-ambiente`, modos host e Docker, e as portas 8001/5173 e 8003/5174.
7. Fazer o `scripts/iniciar.sh` parar de editar arquivos com `sed` e passar a mostrar erros de migration.
8. Criar a API do módulo Tenants (CRUD de revendedores, tenants, filiais, domínios e marcas) com permissões.
9. Completar o `openapi.yaml` e as pastas vazias de `docs/`.
10. Iniciar a Fase 2C (fila via RabbitMQ) conforme o ADR 0003.

**Baixa**
11. Remover os `ExampleTest`, `database/database.sqlite`, `relatorio-fase1.txt` e as regras `/backend/` do `.gitignore`. Adicionar `Claude outputs/` ao `.gitignore`.
12. Apagar ou mover os `.env.bak-*` depois de conferir.
13. Traduzir para pt-BR as mensagens de validação do backend.
14. Instalar o Laravel Boost, como pede o `CLAUDE.md`, para gerar diretrizes específicas do projeto.
