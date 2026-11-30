# ADR 0006 – Cobrança: planos, assinaturas e faturas (Fase 5)

Escopo definido com o usuário em 28/11/2026.

**Dois níveis:** a plataforma vende planos a revendedores (`plans.reseller_id` NULL) e cada revendedor vende os seus às próprias empresas. Em `subscriptions`/`invoices`, `tenant_id` preenchido = cliente é a empresa (vendedor = `reseller_id`); `tenant_id` NULL = cliente é o revendedor (vendedor = plataforma).

**Plano:** preço por ciclo (mensal, trimestral, anual — ao menos um), dias de teste grátis, limites (empresa: `max_users`, `max_branches`; revendedor: `max_tenants`) e módulos do catálogo `config('erp.modules')`. O revendedor só inclui módulos liberados pelo próprio plano. Alterar o plano não muda o valor de assinaturas existentes.

**Assinatura:** copia limites e módulos para o cliente (o vendedor ainda pode ajustar limites à mão). Teste grátis só na primeira assinatura do cliente. Uma assinatura vigente por cliente (índice parcial). Troca de plano: limites/módulos na hora, preço na próxima fatura. Cancelamento anula faturas em aberto e não suspende o acesso.

**Faturas e inadimplência** (`erp:billing:run`, diário às 02:00): fim do teste → primeira fatura; cada novo período gera fatura (sem pular períodos; assinaturas suspensas não acumulam); vencimento = início + `BILLING_DUE_DAYS` (5); vencida → `past_due` com aviso; vencida há mais de `BILLING_GRACE_DAYS` (7) → `suspended` e o cliente é suspenso com `suspended_reason = billing`. A baixa (manual) reativa a assinatura e só reativa o cliente se a suspensão foi da cobrança — suspensão manual continua manual. Gateway de pagamento: Fase 10.

**Módulos:** `->middleware('module:<código>')` bloqueia rotas de módulos não contratados (403); `/me` devolve `modules` para o front-end. Cada fase de negócio (7–18) registra seu código no catálogo e protege as rotas.

**Segurança:** RLS em `plans`, `plan_prices`, `subscriptions`, `invoices`. O revendedor lê a própria assinatura/faturas, mas só altera as das suas empresas (nunca as próprias); a empresa só lê. Testado em SQL direto com papel restrito, incluindo teste de mutação.
