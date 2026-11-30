# ADR 0018 – Apurações do Lucro Real (Fase 9.6, parte C)

Escopo definido com o usuário em 28/11/2026: IRPJ/CSLL pelo **LALUR/LACS com ajustes manuais do contador** (até
haver contabilidade completa), apuração aberta → fechada e guias no contas a pagar. A forma de apuração vem do perfil
fiscal: **trimestral** ou **anual por estimativa** (receita bruta ou balancete de suspensão/redução).

Para um mês do Lucro Real, a lista de apurações tem: ICMS por filial (com CIAP), IPI por filial (só com movimento),
PIS/COFINS não cumulativo e IRPJ/CSLL (trimestral no mês que fecha o trimestre, ou estimativa todo mês).

- **CIAP** (no ICMS, também para o Presumido): ICMS de cada bem do ativo (entrada com tipo SPED 08 → `icms_ciap`) em
  1/48 por mês por 48 meses desde a entrada × coeficiente do mês (saídas tributadas ÷ saídas totais do estabelecimento;
  LC 87/1996, art. 20, §5º). Sem saídas no mês: coeficiente zero, com aviso.
- **IPI** por estabelecimento: débitos das saídas − créditos das entradas de insumo − devoluções − saldo anterior; saldo
  credor transportado. DARF 5123 (conferir o código do produto), dia 25 antecipado.
- **PIS/COFINS não cumulativo**:
  - Débitos: 1,65% / 7,6% das vendas.
  - Créditos: das entradas (9.5) e das devoluções de venda.
  - **Rateio**: só a parte dos créditos ligada à receita tributada é aproveitada; o resto aparece como não aproveitado,
    com aviso sobre exportação/suspensão.
  - Saldo credor por tributo transportado. DARF 6912 e 5856, dia 25 antecipado.
- **LALUR/LACS** (`lalur_entries`, tela de Apurações):
  - O contador lança, por mês: lucro contábil antes do IR/CSLL (negativo = prejuízo), adições e exclusões
    (IRPJ, CSLL ou ambos), e o saldo inicial da parte B (prejuízo fiscal / base negativa de anos anteriores).
  - **Parte B** automática: saldo deixado pela última apuração fechada; senão, o saldo inicial lançado.
  - **Compensação** limitada a 30% do lucro ajustado (Lei 9.065/1995, art. 15). Prejuízo do período soma à parte B.
  - Período fechado não aceita lançamentos.
- **IRPJ/CSLL trimestral**: IRPJ 15% + adicional de 10% acima de R$ 60 mil; CSLL 9%. DARF 0220 e 6012, último dia útil
  do mês seguinte. Sem lucro informado: erro, não fecha.
- **Estimativa mensal**:
  - **Pela receita**: presunção (8%/32% IRPJ, 12%/32% CSLL, ajustável) + outras receitas; adicional acima de
    R$ 20 mil no mês. DARF 2362 e 2484.
  - **Pelo balancete**: IR/CSLL devidos no acumulado do ano (LALUR/LACS de janeiro até o mês) menos as estimativas já
    fechadas. Paga o menor entre isso e a estimativa pela receita; zero = **suspensão**, com aviso para guardar o
    balancete.
  - **Dezembro**: prévia do **ajuste anual** (positivo a pagar até o último dia útil de março, DARF 2430/6773; negativo
    a compensar) e atualização da parte B.
- Códigos de receita e prazos: **conferir com o contador**.
- **Fora desta parte**: contabilidade completa (lucro vindo de lançamentos contábeis), parte B de diferenças
  temporárias, PER/DCOMP de saldos negativos, crédito presumido e regimes especiais de PIS/COFINS, ECF (9.7/futuro).
