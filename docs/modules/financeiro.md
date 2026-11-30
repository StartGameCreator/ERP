# Financeiro

Módulo do plano: **financeiro**. Permissões: `finance.view`, `finance.manage`, `cash.operate` (caixa).

## Contas a receber e a pagar (títulos)

- Gerados automaticamente: **venda faturada** → a receber; **compra recebida** → a pagar; parcelas pela condição de
  pagamento (30/60/90…). Na entrada por XML, as parcelas seguem as **duplicatas da nota**. No PDV, um título por forma
  de pagamento.
- Também podem ser lançados à mão (aluguel, salário…), com categoria do plano de contas.
- **Baixa** total ou parcial. Em atraso, o sistema **sugere juros e multa** (padrão: 1% ao mês, pró-rata por dia, e
  2% de multa — ajustável em *Plano de contas*); dá para dar desconto.
- **Estorno** de uma baixa: lançamento inverso; o título volta a ficar em aberto.
- **Devolução** de venda abate o que está em aberto; se já foi pago, gera um título para devolver ao cliente.

## Contas, caixa e saldos

- Contas do tipo **banco**, **caixa** e **carteira digital**. O saldo é sempre a soma dos lançamentos (que não podem
  ser apagados — só estornados).
- **Transferência** entre contas e **lançamentos avulsos**.
- **Caixa**: conta do tipo caixa só movimenta com o caixa **aberto**. No fechamento você informa o valor contado e o
  sistema lança a **sobra ou quebra**.

## Fluxo de caixa

Realizado (o que entrou/saiu) + previsto (títulos em aberto pelo vencimento), por dia, semana ou mês, com saldo
projetado. Vencidos aparecem à parte.

## Conciliação bancária (OFX)

1. Baixe o extrato **OFX** no banco e importe na conta.
2. Reimportar o mesmo extrato não duplica linhas.
3. Linhas com um único lançamento compatível (mesmo valor e sentido, até 3 dias de diferença) são **pareadas sozinhas**;
   as demais você pareia, ignora ou transforma em lançamento.

## Plano de contas

Receitas e despesas em até dois níveis. As categorias usadas pela geração automática (vendas, compras…) não podem ser
excluídas nem mudar de tipo.

## Ainda não faz

Boleto, Pix e cartão integrados (Fase 10 — HUB de pagamentos), DRE e centros de custo.

Decisão técnica: [ADR 0009](../decisions/0009-financeiro.md).
