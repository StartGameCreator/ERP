# Relatório de homologação — 29/11/2026

Ambiente: imagem de **produção** (nginx + php-fpm 8.4, PostgreSQL 17, Redis), construída deste repositório e
executada localmente, isolada (porta 8090), com o ambiente de demonstração (`erp:demo:seed`). Máquina de teste: 4
núcleos, compartilhada com o ambiente de desenvolvimento e um navegador aberto.

## 1. Varredura de telas (navegador real)

`scripts/homologacao-telas.cjs`: login pela tela com cada papel e abertura de **todas as 54 rotas** do menu e dos apps
(`/pdv`, `/caixa`, `/garcom`).

| Papel | Telas | Sem problema |
|---|---|---|
| Administrador da empresa | 54 | 54 |
| Gerente | 54 | 54 |
| Caixa (funcionário) | 54 | 54 |
| Profissional de saúde | 54 | 54 |
| Revendedor | 54 | 54 |

**Responsivo**: a mesma varredura em **celular (390 px)**, **tablet (820 px)** e **desktop (1366 px)**, conferindo
também que nenhuma tela tem rolagem horizontal. Todas as 54 telas passaram nos três tamanhos (administrador e caixa no
celular; administrador no tablet e no desktop).

**Defeito encontrado e corrigido**: a tela de Pagamentos (`/payments`) não tinha proteção de permissão na interface.
Quem não tinha acesso via "Não foi possível carregar os dados" em vez de ser redirecionado. Agora exige
`finance.manage` ou `billing.manage`, com teste.

## 2. Testes automatizados (suíte completa)

- Back-end: **545+ testes**, PostgreSQL real com RLS.
  - Inclui a política de segurança de todas as rotas e o teste de acesso entre empresas (IDOR).
  - Inclui a integridade financeira, o backup, a LGPD e a sincronização off-line.
- Front-end: **240+ testes**; tipos e lint sem erros.
- Fluxo off-line do SEUPDV no Chrome: vender sem internet, guardar e sincronizar ao voltar.
- **Defeito financeiro encontrado e corrigido**: sem o módulo fiscal, a devolução de venda com desconto reembolsava
  o preço cheio. Corrigido, com teste de regressão.

## 3. Carga

`scripts/carga.cjs`, usuário de caixa autenticado por token, 15 s por endpoint.

| Endpoint | 4 conexões: req/s · p50 · p95 | 20 conexões: req/s · p50 · p95 | Erros |
|---|---|---|---|
| Saúde (sem login) | 20,5 · 180 ms · 374 ms | 25,7 · 808 ms · 1,25 s | 0 |
| Sessão (`/me`) | 17,0 · 224 ms · 379 ms | 19,3 · 1,07 s · 1,81 s | 0 |
| PDV: abrir | 10,5 · 351 ms · 668 ms | 9,7 · 2,1 s · 3,6 s | 0 |
| PDV: buscar produto | 13,3 · 294 ms · 451 ms | 14,9 · 1,4 s · 2,2 s | 0 |
| SEUPDV: catálogo | 12,9 · 302 ms · 467 ms | 11,5 · 1,8 s · 2,9 s | 0 |
| Produtos (lista) | 14,5 · 250 ms · 452 ms | 14,3 · 1,4 s · 3,0 s | 0 |
| Salão (Food) | 9,1 · 461 ms · 628 ms | 8,7 · 2,2 s · 4,9 s | 0 |
| Agenda do dia | 8,6 · 431 ms · 1,04 s | 7,9 · 2,7 s · 4,1 s | 0 |

**Leitura:**

- **Zero erros** sob carga.
- Uma requisição isolada leva cerca de 50 ms.
- A vazão é limitada pela CPU da máquina de teste, que roda junto o banco, o gerador de carga, o ambiente de
  desenvolvimento e um navegador. O PostgreSQL chegou a 70% de CPU **abrindo uma conexão por requisição**.
- Para a operação típica (um caixa faz poucas requisições por minuto; dezenas de caixas simultâneos), a capacidade
  medida já atende com folga.
- O **teste definitivo deve ser repetido no servidor de produção**. A otimização de conexões (PgBouncer em modo
  sessão) fica para essa medição (ADR 0030).

## 4. Diagnóstico de produção (`erp:secrets:check`)

- OK: chave, debug desligado, senhas, **aplicação conectada como papel restrito (sem superusuário nem BYPASSRLS)** e
  dados criptografados.
- ERRO esperado neste teste local: sem https e sem cookie seguro, pois o TLS fica no servidor definitivo.

## 5. Pendente

| Item | Depende de |
|---|---|
| Homologação fiscal na SEFAZ (NF-e, NFC-e, NFS-e, contingência) | certificado A1 renovado e CSC |
| Pagamentos reais (Pix, cartão, maquininha) | credenciais Mercado Pago das empresas |
| E-mails reais (convites, lembretes, cobranças) | SMTP com SPF/DKIM |
| TLS, domínios dos revendedores, carga no servidor definitivo, backup fora do servidor | servidor e domínio |
| Roteiros com usuários reais por perfil | equipe do negócio (ambiente de demonstração pronto) |
