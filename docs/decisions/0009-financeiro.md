# ADR 0009 – Financeiro (Fase 8)

Escopo definido com o usuário em 28/11/2026.

- **Títulos** a receber/pagar (`titles`). Em aberto = valor − pago − abatido. Situação: aberto, parcial, pago, cancelado.
- **Geração automática** (só com o módulo `financeiro` no plano): venda faturada → a receber; compra recebida → a pagar; parcelas pela condição de pagamento (dias), centavos da divisão na 1ª parcela; sem condição = à vista. Devolução abate os títulos em aberto do documento; o que já foi pago vira título oposto (devolver ao cliente / crédito com fornecedor). Tudo na mesma transação do faturamento/recebimento.
- **Baixa** total ou parcial com juros (mensal pró-rata dia) e multa sugeridos por atraso nos títulos a receber — percentuais por empresa (`fin_interest_monthly_bp`, `fin_fine_bp`, padrão 1% a.m. e 2%) — e desconto; valores informados substituem a sugestão. **Estorno** = lançamento inverso; o título volta a ficar em aberto.
- **Lançamentos** (`financial_entries`) são a única fonte do saldo das contas (saldo = inicial + entradas − saídas); não podem ser apagados (trigger). Toda escrita passa pelo `CashBook`.
- **Contas**: banco, caixa e carteira digital (opcionalmente por filial); transferências (par de lançamentos); lançamentos avulsos com categoria obrigatória.
- **Caixa**: conta do tipo caixa só movimenta com sessão aberta; o fechamento compara contado × esperado e lança a sobra/quebra.
- **Plano de contas** (receitas/despesas, 2 níveis) com categorias de sistema usadas pela geração automática.
- **Fluxo de caixa**: realizado (lançamentos) + previsto (títulos em aberto por vencimento) por dia/semana/mês, com saldo projetado; vencidos antes do período à parte.
- **Conciliação OFX** (SGML/XML, Windows-1252): linhas únicas por conta+FITID (reimportar não duplica); pareamento automático só com candidato único (mesmo valor e sentido, ±3 dias); manual, ignorar ou lançar a partir da linha.
- **Acesso**: `tenant` + `module:financeiro`; permissões `finance.view`, `finance.manage`, `cash.operate` (abrir/fechar caixa). RLS nas 8 tabelas.
- **Fora desta fase**: boletos/Pix/cartão integrados (Fase 10 — HUB de pagamentos), DRE e centros de custo.
