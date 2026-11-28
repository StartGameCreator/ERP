# CHECKLIST MESTRE — fonte única de verdade

Legenda: [x] feito e validado · [~] parcial (o que falta está descrito) · [ ] pendente · (→ pacote) onde será entregue.
Regra: uma fase só é marcada CONCLUÍDA quando TODOS os seus itens estão [x]. Cada pacote entregue atualiza este arquivo.

## Ordem de execução
Fase 1 ✔ → Fase 2 (2C aplicado em 28/11; falta só o e2e) → Fase 3A (back-end) → Fase 3B (painéis) → Fase 4 … Fase 20.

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

## FASE 3 — Multi-tenancy e White Label [ ] NÃO INICIADA (3A back-end, 3B painéis)
1 Proprietário principal · 2 Revendedores · 3 Empresas · 4 Filiais · 5 Domínios personalizados
6 Marcas independentes · 7 Logotipos · 8 Cores · 9 Temas · 10 Configurações de marca
11 Resolução do revendedor pelo domínio · 12 Resolução do tenant autenticado
13 Permissões administrativas · 14 Limites por empresa · 15 Limites por revendedor · 16 Auditoria
- [ ] TenantContext + ResellerContext + middlewares
- [ ] Isolamento: tenant_id + policies + PostgreSQL RLS (papel sem superusuário)
- [ ] Testes: uma empresa não acessa dados de outra · segurança · domínio · autorização · isolamento
- [ ] Painel do proprietário · [ ] Painel dos revendedores · [ ] Interface de personalização White Label
- [ ] Regra: personalização visual NÃO altera regras de segurança
- [ ] Critério: dois revendedores, marcas e domínios diferentes, empresas totalmente isoladas

## FASES 4–20 (Prompt Mestre) — todas [ ]
4 White Label/revendedores (aprofundamento) · 5 Assinaturas e planos · 6 ERP central · 7 Estoque/compras/vendas · 8 Financeiro
9 Motor fiscal · 10 HUB de pagamentos · 11 Food · 12 Agenda · 13 Clínicas · 14 Pet · 15 Agro
16 SEUPOS · 17 SEUPOS Food · 18 SEUPDV offline · 19 Homologação geral · 20 Implantação e produção

## TRANSVERSAIS (Prompt Mestre) — acompanhados até o fim
- Segurança: [x] hash de senha · [x] MFA · [x] CSRF · [x] rate limiting · [x] validação · [~] criptografia (TLS na Fase 20) · [ ] backup · [ ] retenção/LGPD · [ ] gestão de segredos · [ ] proteção de arquivos (Fase 3: logotipos)
- Testes: [x] unitários/integração/API/autorização · [ ] multi-tenant (Fase 3) · [ ] financeiros · [ ] fiscais · [ ] offline · [ ] carga · [ ] segurança · [~] interface
- Documentação: [~] /docs/{architecture,database,api,security,integrations,deployment,modules,decisions} · [ ] guia de instalação · [ ] guia de desenvolvimento · [ ] guia de implantação · [ ] manual administrativo · [ ] manual de revendedores · [ ] dicionário de dados · [~] OpenAPI
- Estrutura: [x] /backend→raiz Laravel (decisão registrada) · [ ] /mobile · [ ] /apps/* (fases 16–18)
