# ADR 0012 – Cálculo dos tributos (Fase 9.3)

Escopo definido com o usuário em 28/11/2026: calcular em **orçamentos e pedidos** com **snapshot no faturamento**;
**ST, FCP-ST e IPI somam ao total** (padrão NF-e); **exclusão do ICMS da base de PIS/COFINS (Tema 69) por padrão**;
**crédito de ICMS do Simples (CSOSN 101/201) com alíquota informada por mês**.

- **TaxCalculator** (puro, sem banco): recebe a tributação determinada (9.2) e os valores do item e devolve uma linha
  por tributo (base, alíquota, valor, CST, regra), o valor somado ao total e a memória de cálculo em texto.
  Centavos inteiros, arredondamento meio-para-cima por tributo e por item (o total do documento é a soma dos itens).
  - Valor líquido = produtos − desconto do item − rateio do desconto do documento.
  - IPI sobre o líquido. ICMS: base = líquido (+ IPI para consumidor final, LC 87/1996 art. 13 §2º) − redução;
    diferimento parcial; FCP sobre a mesma base.
  - ICMS-ST: (líquido + IPI) × (1 + MVA ajustada) − redução, ou pauta × quantidade; ST = base × interna do destino −
    ICMS próprio (no Simples, o próprio calculado mesmo sem destaque). FCP-ST sobre a base ST.
  - DIFAL: base única (não contribuinte) ou dupla (contribuinte), sobrescrevível na regra (`difal_base`); FCP do destino.
  - PIS/COFINS: base − ICMS destacado quando a empresa usa a exclusão (Presumido/Real).
  - CBS/IBS (2026): base = líquido − ICMS − PIS − COFINS — **a conferir** com o contador.
  - Crédito do Simples: líquido × alíquota do mês; sem alíquota cadastrada → erro.
- **SalesTaxService**: só age com o módulo "fiscal". Rateia o desconto do pedido (proporcional; centavos que sobram
  no maior item), grava `document_taxes` (uma linha por tributo por item — base das apurações e do SPED), CFOP e memória
  no item e totais no pedido; total = produtos − desconto + ST + FCP-ST + IPI.
  - Rascunho com erro fiscal é salvo (situação "incompleta" com as mensagens); **confirmar e faturar são bloqueados**.
  - **Faturar recalcula na data do faturamento e congela** (`taxes_frozen_at`); regra alterada depois não muda o pedido.
  - Contas a receber usam o total com ST/IPI; devolução restitui proporcionalmente o que foi cobrado (inclusive ST/IPI).
- **Natureza da operação no pedido**: venda (padrão) ou bonificação da plataforma/empresa.
- **Parâmetros da empresa**: Tema 69 ligado por padrão (tenants.fiscal_exclude_icms_from_pis_cofins) e alíquota de crédito
  do Simples por mês (`simples_credit_rates`), na tela "Regime tributário". O simulador também calcula valores quando
  recebe quantidade e preço.
- **Compras ficam para a 9.5**: na compra, os tributos são os da nota do fornecedor (o emitente é ele). Calcular pelas
  nossas regras daria valores estimados que divergiriam da nota real; os créditos (ICMS, IPI, PIS/COFINS, CBS/IBS) virão
  do XML importado, com vínculo item ↔ produto.
- **Fora desta etapa**: frete/seguro/outras despesas no documento, ISS, monofásico de combustíveis.
