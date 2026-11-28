# ADR 0011 – Motor de regras tributárias (Fase 9.2)

Escopo definido com o usuário em 28/11/2026: regras da **plataforma + empresa**; naturezas de **vendas, devoluções,
transferências e outras remessas**; **ICMS-ST com mecanismo completo**; **CBS/IBS com as alíquotas de teste de 2026**.
UFs iniciais: GO e DF.

- **Natureza da operação** (`fiscal_operations`): tipo (venda, devolução de venda, devolução de compra, transferência,
  bonificação, remessa para conserto, demonstração ou industrialização), sentido, finalidade (finNFe), se gera receita e
  o **mapa de CFOP** por natureza do item (revenda/produção), situação de ST (substituto/substituído) e não contribuinte
  na interestadual (6107/6108). A plataforma tem uma natureza por tipo; a empresa cria as suas (ex.: "Venda balcão").
- **Regra fiscal** (`fiscal_rules`) trata de **um tributo** (CFOP, ICMS, ICMS-ST, IPI, PIS/COFINS ou CBS/IBS):
  condições opcionais (tipo/natureza da operação, regime do emitente, UF de origem e destino, âmbito, tipo do
  destinatário, consumidor final, prefixo de NCM, CEST, origem, natureza do item, produto) → resultado validado por
  tributo, com vigência, fonte legal, "conferida pelo contador" e ativa/inativa. Cada tributo é resolvido à parte, então
  uma exceção de PIS/COFINS por NCM não obriga a repetir o ICMS.
- **Escolha da regra** (`RuleResolver`): candidatas ativas, vigentes e com condições compatíveis; **regra da empresa vence
  a da plataforma**; no mesmo nível vence a mais específica. Pesos em potências de 2 (produto > NCM mais longo > CEST >
  natureza > tipo de operação > origem > natureza do item > UF destino > UF origem > âmbito > destinatário > consumidor
  final > regime): cada combinação tem pontuação única e uma condição mais forte supera a soma das mais fracas.
  **Empate = erro de configuração** com o nome das regras; nunca há escolha silenciosa.
- **Determinação** (`TaxDetermination`) devolve parâmetros e o **porquê** (regra, nível, condições, fonte, conferência):
  - ICMS: CST no regime normal, CSOSN no Simples/MEI (uma regra pode trazer os dois); alíquota `auto` = tabela oficial.
  - ICMS-ST do emitente: MVA original e **ajustada** nas interestaduais (Conv. ICMS 142/2018), alíquota interna do
    destino, pauta, FCP-ST; o CST/CSOSN passa à versão "com ST" (00→10, 20→70, 102→202…) e o CFOP a 5401/5403/6401/6403.
    Mercadoria já tributada por ST (CST 60/CSOSN 500) usa 5405/6404.
  - DIFAL: saída interestadual a consumidor final; não contribuinte → recolhe o remetente (EC 87/2015, LC 190/2022).
  - CFOP: regra de CFOP, se houver; senão o mapa da natureza. O 1º dígito é conferido (5/6 saída, 1/2 entrada).
  - Valores (base, imposto, arredondamento) ficam para a 9.3.
- **Simulador** (`POST /fiscal/simulate`, tela "Simulador fiscal"): filial, natureza, produto, destinatário (ou filial
  de destino na transferência) e data → tributação com erros ("falta configurar") e avisos ("a conferir").
- **Regras-base semeadas** (`erp:fiscal:reference seed`, `Data/rules.php`), todas **a conferir pelo contador**:
  - ICMS GO e DF por natureza: venda e bonificação tributadas (CST 00 / CSOSN 102); devoluções (00 / 900); transferência interna sem
    incidência (41, ADC 49 / LC 204/2023) e interestadual com transferência do crédito (00, Conv. ICMS 178/2023);
    remessas com suspensão (50).
  - PIS/COFINS: Simples/MEI no DAS (CST 49); Presumido 0,65%/3% na venda; Real 1,65%/7,6% na venda e crédito na
    devolução; demais saídas sem receita (CST 49).
  - CBS 0,9% e IBS 0,1% na venda de Presumido/Real em 2026 (CST 000, cClassTrib 000001, LC 214/2025).
  - Benefícios, MVA e FCP por produto **não** são semeados: dependem do produto e do enquadramento.
  - Semear de novo não sobrescreve regra existente (chave `seed_key`).
- **Acesso**: módulo "fiscal" do plano. Plataforma grava só as regras compartilhadas (sem regra por produto); empresa vê as
  da plataforma (só leitura, com "criar exceção da empresa") e grava as suas; revendedor só consulta. RLS: leitura das
  compartilhadas + próprias; gravação de compartilhada só com `app_is_platform()`.
- **Fora desta etapa**: cálculo de valores (9.3), ISS/serviços, cálculo do crédito do Simples (CSOSN 101), regras de
  outras UFs.
