# Estoque, vendas e compras

Módulo do plano: **estoque**. Permissões: `stock.*`, `sales.*`, `purchases.*`.

## Estoque

- O estoque é **por filial** e é sempre a soma dos **movimentos** (entradas e saídas). Um movimento nunca é alterado
  nem apagado; erro se corrige com outro movimento.
- Cada produto tem, por filial: **físico** (o que existe) e **reservado** (o que está separado para pedidos
  confirmados). **Disponível** = físico − reservado.
- Operações: **ajuste** (entrada ou saída com motivo), **inventário** (você informa a contagem e o sistema lança só a
  diferença) e **transferência** entre filiais.
- **Estoque negativo**: bloqueado por padrão; quem tem `settings.manage` pode liberar na própria tela de Estoque.
- **Custo médio** ponderado da empresa, recalculado a cada compra recebida.
- Duas vendas ao mesmo tempo nunca usam o mesmo saldo (o sistema trava o saldo durante a operação).

## Vendas

```
Orçamento:  rascunho → aprovado ou recusado → convertido em pedido   (não mexe no estoque)
Pedido:     rascunho → confirmado (reserva) → faturado (baixa)       ou cancelado
```

- **Preço**: da tabela escolhida ou da padrão; descontos por item e no total.
- **Confirmar** reserva o estoque; **cancelar** libera a reserva.
- **Faturar** baixa o estoque, gera as **contas a receber** (pela condição de pagamento) e, com o módulo fiscal,
  **congela os impostos** e permite emitir a NF-e/NFC-e.
- Orçamento vencido não vira pedido.
- **Devolução** de pedido faturado: volta ao estoque, limitada ao que foi faturado e ainda não devolvido; o valor
  devolvido inclui a parte do desconto e dos impostos cobrados (ST/IPI); abate as contas a receber em aberto ou gera
  crédito a devolver ao cliente.

**Com o módulo fiscal**, o pedido mostra o painel **Tributos**: CFOP, impostos por item, memória de cálculo e o
total com ST/IPI. Pedido com tributação incompleta é salvo, mas não confirma nem fatura. Veja o [manual fiscal](fiscal.md).

## Compras

```
Pedido de compra:  rascunho → enviado → recebido   (ou cancelado)
```

- **Receber** dá entrada no estoque da filial, atualiza o custo médio e gera as **contas a pagar**.
- **Devolução de compra**: sai do estoque, limitada ao recebido.
- **Notas de entrada (XML)** — com os módulos estoque + fiscal, a compra pode entrar pelo XML da nota do fornecedor,
  conferida com o pedido, com o custo líquido dos créditos e as contas a pagar pelas duplicatas. Veja
  [Fiscal → Notas de entrada](fiscal.md#notas-de-entrada-xml-do-fornecedor).

## Numeração

Orçamentos, pedidos, compras e devoluções têm numeração própria e sequencial por empresa.

Decisão técnica: [ADR 0008](../decisions/0008-estoque-vendas-compras.md).
