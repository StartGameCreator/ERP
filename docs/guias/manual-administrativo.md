# Manual administrativo (plataforma)

Para quem administra a plataforma inteira: cadastra revendedores, vende planos, acompanha a cobrança e cuida da
segurança. Usuários de revendedor e de empresa veem só o que é deles (ver
[manual-revendedores.md](manual-revendedores.md)).

## Hierarquia

**Plataforma → Revendedores → Empresas (lojistas) → Filiais e usuários.**

- Cada empresa só enxerga os próprios dados; isso é garantido pelo banco (RLS), não só pela tela.
- O que cada empresa usa depende dos **módulos do plano**:

  | Grupo | Módulos |
  |---|---|
  | Gestão | Estoque/compras/vendas, Financeiro, Fiscal, HUB de pagamentos, PDV |
  | Segmentos | Food, Agenda, Clínicas, Pet, Agro |

## Primeiro acesso

1. O administrador é criado na instalação (`php artisan erp:create-admin`).
2. Em **Meu perfil**, ligue a **verificação em duas etapas (MFA)**.
3. Em **Configurações**, confira o nome da plataforma e o e-mail de suporte.

## Revendedores

- **Revendedores** → Novo: razão social, documento, contato, UF/cidade (aparece no mapa).
- **Marca do revendedor** (logotipo, cores, domínio próprio, e-mail de suporte): na linha do revendedor → Marca.
  - O domínio só vale depois de verificado (registro DNS TXT `_erp-verify.<domínio>`; a verificação roda de hora em
    hora).
- Suspender um revendedor bloqueia o acesso dele e das empresas dele.

## Planos, assinaturas e cobrança

- **Planos**: nome, módulos incluídos, limites (usuários, filiais) e preços por ciclo (mensal/anual).
- **Assinaturas**: liga o revendedor ao plano. As faturas são geradas automaticamente (`erp:billing:run`, todo dia).
- **Faturas**: acompanhamento, baixa manual ou pagamento por Pix/cartão (Mercado Pago, se configurado em
  **Recebimento**). Sem pagamento após o prazo e a carência, a assinatura é suspensa automaticamente, com aviso.

## Empresas

- **Empresas**: todas as empresas, de todos os revendedores; filtro por revendedor e situação.
- **Mapa de clientes**: revendedores e empresas por estado e cidade.

## Usuários, papéis e segurança

- **Usuários**: convite por e-mail (link válido por 7 dias), suspensão (encerra as sessões) e redefinição de acesso.
- **Papéis**: os de sistema são fixos; crie papéis próprios combinando permissões. Ninguém concede permissão que
  não tem.
- **Auditoria**: quem fez o quê e quando, com antes e depois.
  - É só de inclusão; nem a plataforma altera.
  - Acessos a prontuário também ficam registrados.

## Marketing e rastreamento

Em **Marketing e rastreamento**:

- cadastre os IDs do Google Analytics, Tag Manager, Google Ads, Meta, TikTok, Microsoft, LinkedIn e Pinterest e as
  verificações do Search Console/Bing para o **domínio da plataforma**;
- envie `https://<domínio>/sitemap.xml` no Search Console e no Bing.

As ferramentas só rodam nas páginas públicas (login e afins) e depois do aceite de cookies. Revendedores e empresas
têm a configuração deles (ADR 0031).

## LGPD

Em **Pessoas** (dentro da empresa), cada titular tem:

- **LGPD**: relatório dos dados tratados;
- **Anonimizar**: com motivo, irreversível.

Notas fiscais, títulos e prontuários são mantidos pelos prazos legais (ADR 0029). Os prazos de retenção de dados
técnicos estão no `.env` (`RETENTION_*`).

## Rotina recomendada

| Quando | O quê |
|---|---|
| Diário | Conferir faturas vencidas e empresas suspensas; olhar alertas de transmissão fiscal. |
| Semanal | Auditoria de ações sensíveis (papéis, anonimizações, cancelamentos de nota). |
| Mensal | Testar a restauração de um backup (ver [implantacao.md](implantacao.md)); rodar `php artisan erp:secrets:check`. |
