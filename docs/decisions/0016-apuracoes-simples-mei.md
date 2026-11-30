# ADR 0016 – Apurações do Simples Nacional e do MEI (Fase 9.6, parte A)

Escopo definido com o usuário em 28/11/2026: **Simples e MEI primeiro** (Presumido e Real nas próximas partes, com
LALUR/LACS e ajustes do contador); apuração **aberta → fechada**; **valores + título a pagar**.

- **Receita bruta do mês** = itens de vendas faturadas no mês (valor menos descontos, sem ST/IPI somados ao total)
  − devoluções de venda do mês (na proporção sem os tributos somados). Anexo por item: revenda → I, produção própria
  (tipo SPED 03/04/05) → II, serviço → III/IV/V (Anexo IV pelo enquadramento; III × V pelo fator "r").
- **RBT12** = receita dos 12 meses anteriores (sistema + receita informada manualmente para o período anterior ao uso
  do sistema). Início de atividade: média dos meses ativos × 12; no primeiro mês, a receita do mês × 12 (art. 18, §2º).
- **Alíquota efetiva** = (RBT12 × nominal − parcela a deduzir) ÷ RBT12, pela faixa de cada anexo; tabelas e partilha em
  `app/Modules/Fiscal/Data/simples.php` (LC 123/2006, Anexos I–V, redação da LC 155/2016), **a conferir**.
- **Segregação**: receita de mercadoria com ICMS já retido por ST (CST 60/CSOSN 500 no item) paga o DAS sem a fatia do
  ICMS da partilha. Monofásico de PIS/COFINS fica para quando o produto tiver essa marcação.
- **Avisos**: RBT12 acima de R$ 3,6 mi (ICMS/ISS fora do DAS) e de R$ 4,8 mi (exclusão do Simples).
- **MEI**: DAS fixo = 5% do salário mínimo + R$ 1 (ICMS, se vende mercadoria) + R$ 5 (ISS, se presta serviço). O salário
  mínimo é parâmetro da plataforma com vigência (`fiscal_parameters`; 2025 = R$ 1.518, Decreto 12.342/2024). Sem o valor
  do ano, a apuração mostra o erro e não fecha. Acompanha o limite anual (R$ 81 mil; R$ 6.750 por mês no ano de início),
  com alerta em 80% e nos excessos de até 20% e acima de 20%.
- **Fechar** (só mês encerrado, sem erros, com `fiscal.manage`): grava o resultado com a memória de cálculo, gera o
  título a pagar ("DAS Simples Nacional MM/AAAA", categoria Impostos e taxas) com vencimento no dia 20 do mês seguinte
  (fim de semana → segunda; feriados a conferir) e **trava o mês**: faturar, devolver venda ou dar entrada de nota com
  data nele é recusado.
- **Reabrir**: motivo obrigatório (mín. 10 caracteres); não reabre com a guia paga; cancela a guia em aberto; registra
  na auditoria. A apuração reaberta fica no histórico.
- **Tela "Apurações"** (prévia, detalhe por anexo/limite do MEI, fechar/reabrir, receitas anteriores e folha) e
  **Parâmetros** (plataforma) em "Regras fiscais".
