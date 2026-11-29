# ADR 0017 – Apurações do Lucro Presumido e do ICMS (Fase 9.6, parte B)

Escopo definido com o usuário em 28/11/2026: **ICMS mensal já nesta parte** (reaproveitado pelo Lucro Real),
**regime de competência**, **presunção padrão ajustável pela empresa**, **outras receitas informadas no mês**.

- **Estrutura**: um mês passa a ter uma lista de apurações. Simples → DAS; MEI → DAS-MEI; Presumido → ICMS por filial
  + PIS/COFINS + (no mês que fecha o trimestre) IRPJ/CSLL. Cada uma tem valor, guias (código e vencimento), erros,
  avisos e detalhe; fecha e reabre sozinha. `tax_assessments` ganhou a filial; IRPJ/CSLL é guardado pelo 1º mês do
  trimestre e, fechado, trava os três meses. Classes em `app/Modules/Fiscal/Services/Assessments`.
- **ICMS por estabelecimento** (filial/IE), mensal:
  - Débitos: ICMS das vendas faturadas no mês.
  - Créditos: das notas de entrada recebidas no mês (9.5) e estorno proporcional das devoluções de venda.
  - Saldo credor: o do mês anterior **fechado** é abatido; o que sobra passa para o mês seguinte.
  - À parte, sem compensar créditos: FCP; ICMS-ST e FCP-ST por UF de destino; DIFAL do remetente por UF de destino.
    Para outro estado são guias GNRE, com aviso de que em regra se recolhem por operação.
  - Vencimento: dia 10 do mês seguinte por UF (a conferir no RCTE-GO/RICMS-DF; fim de semana → próximo dia útil).
  - CIAP e IPI ficam para o Lucro Real (9.6C).
- **PIS/COFINS cumulativo**, mensal: soma do PIS/COFINS calculado nas vendas faturadas (já com Tema 69) − parte das
  devoluções. Receitas financeiras não entram. DARF 8109 e 2172; vencimento dia 25, antecipado se não for dia útil.
- **IRPJ/CSLL trimestral**:
  - Base do IRPJ = mercadorias × 8% + serviços × 32% + outras receitas (100%). IRPJ 15% + adicional de 10% acima de
    R$ 60 mil no trimestre.
  - Base da CSLL = mercadorias × 12% + serviços × 32% + outras receitas. CSLL 9%.
  - Percentuais ajustáveis em *Regime tributário* (`tenants.fiscal_presumption`; igual ao padrão = nulo). Ajuste
    gera aviso "conferir com o contador".
  - DARF 2089 e 2372, quota única no último dia útil do mês seguinte ao trimestre.
- **Valores informados por mês** (`fiscal_monthly_inputs`, antes `simples_monthly_inputs`): receita fora do sistema
  (RBT12), folha (fator "r") e outras receitas (IRPJ/CSLL do Presumido).
- **Fechar** gera **um título a pagar por guia** (categoria Impostos e taxas; ICMS com a filial). **Reabrir** cancela
  todas as guias da apuração, se nenhuma foi paga.
- **Fora desta parte**: regime de caixa, quotas do IRPJ/CSLL, feriados no vencimento, devolução de compra como débito
  de ICMS (a nota de devolução ainda não é emitida pelo sistema).
