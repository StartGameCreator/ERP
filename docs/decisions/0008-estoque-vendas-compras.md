# ADR 0008 – Estoque, vendas e compras (Fase 7)

Escopo definido com o usuário em 28/11/2026.

- **Estoque por filial**, derivado de movimentos: `stock_balances` (físico e reservado) + `stock_movements` imutáveis (trigger bloqueia UPDATE/DELETE; correção = novo movimento), cada um com o saldo resultante e ordem exata (`seq`). Motivos: recebimento, faturamento, devoluções, ajuste, inventário (contagem → só a diferença) e transferência entre filiais.
- **Única porta de escrita:** `StockService`, que trava a linha do saldo (`SELECT … FOR UPDATE`) em toda alteração — vendas simultâneas não usam o mesmo saldo. Serviços (`type=service`) não têm estoque.
- **Quantidades** `numeric(15,3)` com `bcmath` (sem ponto flutuante), respeitando as casas decimais da unidade. Valores em centavos.
- **Estoque negativo:** configurável por empresa (`tenants.allow_negative_stock`, padrão bloqueado) → `422 INSUFFICIENT_STOCK` com o disponível.
- **Venda:** orçamento (não mexe no estoque; aprovar, recusar, converter em pedido; vencido não converte) e pedido (rascunho → **confirmado reserva** → **faturado baixa**; cancelar libera a reserva; faturado só por devolução). Preço do item: tabela escolhida/padrão ou base; descontos por item e no total.
- **Compra:** rascunho → enviado → **recebido** (entrada na filial + custo médio ponderado da empresa) ou cancelado. Recebimento é integral nesta fase.
- **Devoluções** de venda (volta ao estoque) e de compra (sai, respeitando o saldo), limitadas ao faturado/recebido e ainda não devolvido; valor pelo preço líquido do item (venda) ou custo (compra).
- **Numeração** sequencial por empresa e tipo (orçamento, pedido, compra, devoluções), atômica (`INSERT … ON CONFLICT … RETURNING`).
- **Acesso:** usuário de empresa (`tenant`) com o módulo `estoque` do plano (`module:estoque`); permissões `stock.*`, `sales.*`, `purchases.*`. RLS em todas as tabelas novas.
- **Fora desta fase:** contas a receber/pagar geradas por venda/compra (Fase 8), nota fiscal (Fase 9), recebimento parcial, lote/validade.
