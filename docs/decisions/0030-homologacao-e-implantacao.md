# 0030 — Homologação geral (Fase 19) e implantação (Fase 20)

Data: 29/11/2026 · Situação: aceita (parte que não depende de A1, servidor nem domínio)

## Contexto

O certificado A1 está vencido (renovação prevista) e ainda não há servidor nem domínio de produção. Esta etapa faz
tudo o que é possível sem eles e lista o que fica pendente.

## Homologação (Fase 19)

- **Ambiente de demonstração** (`php artisan erp:demo:seed [--password=…]`), idempotente:
  - revendedor e empresa "Demonstração" com **todos os módulos** e dados de exemplo em cada um;
  - um usuário por papel (revenda, administrador, gerente, caixa, profissional de saúde);
  - a senha é informada ou gerada e mostrada uma vez.
- **Varredura de telas** (`scripts/homologacao-telas.cjs`, navegador real):
  - entra pela tela de login com cada papel e abre **todas** as rotas do menu e as telas dos apps;
  - registra erro de JavaScript, resposta 5xx da API e tela de erro;
  - sai com erro se achar problema.
- **Teste de carga** (`scripts/carga.cjs`): requisições concorrentes autenticadas nos endpoints mais usados, com
  tempos p50/p95/p99, vazão e erros. Deve rodar contra a imagem de produção.
- **Testes automatizados** de segurança, financeiros e off-line (ADR 0029 e 0028).
- Resultado em [docs/homologacao/RELATORIO-2026-11-29.md](../homologacao/RELATORIO-2026-11-29.md).

## Implantação (Fase 20)

- **Imagem de produção** (`infrastructure/docker/production/Dockerfile`):
  - build em estágios: dependências PHP sem as de desenvolvimento, build do front-end (SPA + PWAs);
  - imagem final com **nginx + php-fpm 8.4** (opcache, extensões da NF-e, cliente PostgreSQL 17 para o backup);
  - teste de saúde em `/api/v1/health`.
  - A mesma imagem roda **web**, **fila** (`queue`), **agendador** (`scheduler`) e **migrate** (migrations,
    permissões e papel restrito do banco).
  - Na entrada, gera os caches de configuração com as variáveis do ambiente.
  - Cabeçalhos de segurança, `sw.js`/`precache.json` sem cache, `/assets` com cache longo, rotas da SPA servindo o
    `index.html`.
- **`docker-compose.production.yml`**: app, fila, agendador, migrate (sob demanda), PostgreSQL 17 e Redis com senha.
  O TLS fica num proxy na frente (guia de implantação).
- **CI** (`.github/workflows/ci.yml`):
  - back-end com PostgreSQL 17 real (Pint e a suíte completa);
  - front-end (tipos, lint, testes e build de produção);
  - a cada push e pull request, sem segredos.
  - O projeto inteiro foi formatado pelo Pint para o CI poder exigir `pint --test`.
- **Verificado localmente**: a imagem foi construída e a pilha de produção subiu isolada (projeto Docker próprio,
  porta 8090, banco e segredos de teste). Conferido:
  - saúde e SPA;
  - aplicação conectando como papel restrito (`erp:secrets:check`);
  - demonstração criada;
  - varredura de telas e teste de carga.

## Decisão sobre conexões persistentes ao banco

No teste de carga, o custo maior foi abrir uma conexão nova ao PostgreSQL por requisição. **Não** foram adotados:

- **pooler em modo transação**: misturaria o contexto de RLS de empresas diferentes, que é guardado na sessão do
  banco;
- **conexão persistente do PHP**: o ganho medido foi inconclusivo numa máquina compartilhada, e o risco é sobrar
  contexto de uma requisição interrompida.

Reavaliar no servidor de produção, com medição limpa. Se necessário, PgBouncer em **modo sessão**, com o contexto
redefinido no início de toda requisição.

## Pendente (depende de recursos externos)

- **A1 e SEFAZ**: homologação da NF-e/NFC-e/NFS-e, contingência no SEUPDV, notas de produtor rural.
- **Servidor e domínio**: TLS, domínios dos revendedores, cópia do backup para fora do servidor, monitoramento
  externo, teste de carga no servidor definitivo.
- **Credenciais**: Mercado Pago real, e-mail (SMTP com SPF/DKIM), WhatsApp oficial.
- **Homologação com usuários reais**: roteiros por perfil em cima do ambiente de demonstração.
