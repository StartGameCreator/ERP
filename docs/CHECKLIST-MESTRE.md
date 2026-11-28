# CHECKLIST MESTRE — fonte única de verdade

Legenda: [x] feito e validado · [~] parcial (o que falta está descrito) · [ ] pendente · (→ pacote) onde será entregue.
Regra: uma fase só é marcada CONCLUÍDA quando TODOS os seus itens estão [x]. Cada pacote entregue atualiza este arquivo.

## Ordem de execução
Fase 1 ✔ → Fase 2 (falta só o e2e) → Fase 3A ✔ + 3B ✔ (falta ativar RLS no .env e conferir no navegador) → **Fase 4** … Fase 20.

---
## FASE 1 — Ambiente [x] CONCLUÍDA (23/23)

## FASE 2 — Fundação e identidade visual [~] QUASE CONCLUÍDA (falta e2e com usuário real)
Validação 28/11/2026: back-end 56/56 testes · front-end 50/50 testes · lint 0 · build OK · RabbitMQ OK
### A. Back-end
- [x] 1 Laravel 13 · [x] 2 PostgreSQL · [x] 3 migrations · [x] 4 Eloquent · [x] 5 Sanctum
- [x] 6 API /api/v1 · [x] 7 erros globais · [x] 8 respostas JSON padronizadas
- [x] 9 Logs — canais app/security/audit + eventos (validado 28/11)
- [x] 10 Auditoria · [x] 11 Estrutura modular
- [x] 12 Filas — worker, jobs, agendador (validado 28/11; contêineres erp_queue/erp_scheduler)
- [x] 13 Redis
- [x] 14 RabbitMQ — driver 15.0.x (o 14.5 é incompatível com Laravel 13.7+); `erp:queue:check` OK em 28/11
- [x] 15 OpenAPI — `php artisan erp:openapi` → docs/api/openapi.generated.yaml (22 caminhos)
### B. Autenticação
- [x] Login · [x] Logout · [x] Recuperação de senha · [x] Alteração de senha · [x] Verificação de e-mail
- [x] Sessões — registro, listagem, encerramento (validado 28/11)
- [x] Controle de dispositivos — tokens + sessões (validado 28/11)
- [x] MFA · [x] Proteção contra tentativas · [x] Middleware · [x] SPA (cookie) e mobile (token)
### C. Banco de dados
- [x] 12 migrations em UUID · [x] FKs e índices · [x] testes de migrations e relacionamentos
### D. Front-end
- [x] React/TS strict/Vite/Router/Query/Axios/Zustand/RHF/Zod/Tailwind/Lucide
- [x] Login · [x] Recuperação · [x] Dashboard · [x] Menu lateral · [x] Barra superior · [x] Perfil · [x] Configurações · [x] Tema claro/escuro
- [x] Área de notificações — alertas de segurança em fila (validado 28/11)
### E. Componentes (18) [x] criados · [x] estados cobertos por teste (2C)
### F. Design tokens [x]
### G. Testes
- [x] Autenticação · [x] Rotas protegidas · [x] API · [x] Validação · [x] Persistência · [x] Permissões · [x] Tema
- [~] Layout responsivo — Playwright (desktop/tablet/celular) entregue; FALTA rodar `scripts/e2e.sh` com um usuário real
- [x] Testes das telas: Perfil, MFA, Sessões/Dispositivos, Configurações, Auditoria, Dashboard, Notificações (50 testes front verdes)
### Pendências extras da Fase 2
- [x] Mensagens de validação em português (lang/pt_BR)
- [x] Pacote do front-end — code-splitting por página: 598 kB → 266 kB
- [x] Commit limpo do repositório (branch ambiente/docker-e-marca)
- [ ] Atualizar symfony/http-kernel, mailer e routing (5 avisos do `composer audit`)

## FASE 3 — Multi-tenancy e White Label [~] 3A e 3B PRONTAS · falta ativar RLS no .env e validar no navegador com usuário real
Decisão: docs/decisions/0005-multi-tenancy.md · Validação 28/11/2026: 119 testes back-end verdes (63 novos da 3A)
- [x] 1 Proprietário principal (administrador da plataforma vê e gerencia tudo)
- [x] 2 Revendedores (API; criar/alterar e limites só pela plataforma)
- [x] 3 Empresas (API; revendedor cria/suspende; empresa edita só dados cadastrais)
- [x] 4 Filiais (API; matriz única; código único por empresa)
- [x] 5 Domínios personalizados (revendedor cadastra; só a plataforma verifica)
- [x] 6 Marcas independentes · [x] 7 Logotipos (PNG/JPG/WebP, SVG recusado) · [x] 8 Cores (hex + contraste AA) · [x] 9 Temas (padrão claro/escuro/sistema) · [x] 10 Configurações de marca
- [x] 11 Resolução do revendedor pelo domínio (só domínio verificado de revendedor ativo)
- [x] 12 Resolução do tenant autenticado (+ bloqueio de conta de outro domínio e de empresa/revendedor suspenso)
- [x] 13 Permissões administrativas (branches.view/manage; escopo por nível)
- [x] 14 Limites por empresa (usuários, filiais) · [x] 15 Limites por revendedor (empresas)
- [x] 16 Auditoria (alterações de revendedor/empresa/filial/domínio/marca registradas)
- [x] TenantContext + middleware ResolveTenancy (contexto único de empresa e revendedor)
- [x] Isolamento: escopos Eloquent + PostgreSQL RLS (resellers, tenants, branches, domains, brands, audit_logs)
- [~] RLS em execução: código pronto (`erp:db:app-role`, conexão `pgsql_owner`); FALTA ativar no .env (DB_APP_USERNAME/DB_APP_PASSWORD) e rodar `bash scripts/04-preparar-ambiente.sh`
- [x] Testes: empresa não acessa outra (404) · RLS em SQL direto (com teste de mutação) · domínio · autorização · limites · campos protegidos
- [x] Painel do proprietário (Revendedores: criar, limites, suspender; marca e domínios de qualquer revendedor; verificar domínio)
- [x] Painel dos revendedores (Empresas: criar, suspender, limites · Filiais · Marca)
- [x] Interface de personalização White Label (cores com prévia e contraste AA, tema padrão, logotipo/favicon, domínios)
- [x] Painel da empresa (Minha empresa: só dados cadastrais · Filiais)
- [x] Front-end aplica a marca do domínio (GET /api/v1/brand): cores, título, favicon, logotipo e tema padrão; sem revendedor, marca padrão
- [x] Regra: personalização visual NÃO altera regras de segurança
- [~] Critério: dois revendedores, marcas e domínios diferentes, empresas totalmente isoladas — coberto por testes de API e de telas (77 front); falta conferir no navegador com usuários reais
- Fora do RLS (isolados na aplicação): users, roles/permissions, tokens — ver ADR 0005

## FASES 4–20 (Prompt Mestre) — todas [ ]
4 White Label/revendedores (aprofundamento) · 5 Assinaturas e planos · 6 ERP central · 7 Estoque/compras/vendas · 8 Financeiro
9 Motor fiscal · 10 HUB de pagamentos · 11 Food · 12 Agenda · 13 Clínicas · 14 Pet · 15 Agro
16 SEUPOS · 17 SEUPOS Food · 18 SEUPDV offline · 19 Homologação geral · 20 Implantação e produção

## TRANSVERSAIS (Prompt Mestre) — acompanhados até o fim
- Segurança: [x] hash de senha · [x] MFA · [x] CSRF · [x] rate limiting · [x] validação · [~] criptografia (TLS na Fase 20) · [ ] backup · [ ] retenção/LGPD · [ ] gestão de segredos · [x] proteção de arquivos (logotipos: tipo/tamanho/dimensão, sem SVG)
- Testes: [x] unitários/integração/API/autorização · [x] multi-tenant (3A: aplicação + RLS) · [ ] financeiros · [ ] fiscais · [ ] offline · [ ] carga · [ ] segurança · [~] interface
- Documentação: [~] /docs/{architecture,database,api,security,integrations,deployment,modules,decisions} · [ ] guia de instalação · [ ] guia de desenvolvimento · [ ] guia de implantação · [ ] manual administrativo · [ ] manual de revendedores · [ ] dicionário de dados · [~] OpenAPI
- Estrutura: [x] /backend→raiz Laravel (decisão registrada) · [ ] /mobile · [ ] /apps/* (fases 16–18)
