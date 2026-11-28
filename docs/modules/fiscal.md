# Fiscal — manual do motor fiscal

Módulo do plano: **fiscal** (o *Regime tributário* aparece para qualquer empresa). Permissões: `fiscal.view`
(consultar), `fiscal.manage` (regime, regras, emissor), `fiscal.issue` (emitir notas). UFs atendidas hoje:
**Goiás (GO)** e **Distrito Federal (DF)**. Termos técnicos: veja o [glossário](../guias/glossario-fiscal.md).

> **Importante.** O sistema implementa o **mecanismo** (regras com vigência, cálculo, notas, créditos). Os
> **parâmetros** (alíquotas, benefícios, MVA) precisam ser conferidos por um **contador**. Tudo que ainda não foi
> conferido aparece marcado **"a conferir"** — inclusive as regras-base que já vêm prontas.

## Como as peças se encaixam

```
Tabelas oficiais (NCM, CFOP, CST, alíquotas, municípios)
        │
Regime da empresa ──► Regras fiscais (plataforma + empresa) ──► Determinação: "qual CFOP, CST, alíquota… e por quê"
                                                                     │
Pedido / PDV ───────────────────────────────────────────────────► Cálculo dos valores por item ──► congelado no faturamento
                                                                     │
                                                       NF-e / NFC-e (XML assinado + DANFE)

Compra (XML do fornecedor) ──► vínculo dos itens ──► créditos + custo líquido ──► estoque e contas a pagar
```

## 1. Regime tributário

*Menu: Regime tributário.*

| Regime | O que o sistema assume |
|---|---|
| MEI | CRT 4; impostos no DAS fixo |
| Simples Nacional (ME/EPP) | CRT 1 (ou 2 se a receita passou do sublimite estadual); informe os **anexos** das atividades |
| Lucro Presumido | CRT 3; PIS/COFINS **cumulativo** (0,65% e 3%); IRPJ/CSLL trimestral |
| Lucro Real | CRT 3; PIS/COFINS **não cumulativo** (1,65% e 7,6% com créditos); IRPJ/CSLL **trimestral** ou **anual por estimativa** (receita bruta ou balancete de suspensão/redução) |

- O regime vale a partir do **1º dia de um mês**. Mudar de regime encerra o anterior na véspera: o **histórico fica**
  e notas antigas continuam calculadas pelo regime da época.
- Na mesma tela, com o módulo fiscal: **Tema 69** (tirar o ICMS da base de PIS/COFINS — ligado por padrão) e a
  **alíquota de crédito do Simples** de cada mês (para notas com CSOSN 101/201).

## 2. Tabelas oficiais

Carregadas por `php artisan erp:fiscal:reference all` (plataforma):

| Tabela | Origem |
|---|---|
| NCM (15 mil códigos) | Portal Único Siscomex |
| Municípios (5.571) | IBGE |
| CFOP, CST/CSOSN de ICMS, IPI, PIS/COFINS | Escritas a partir dos manuais oficiais |
| Alíquotas de ICMS | Interestaduais 7% / 12% e 4% para importados (Resoluções do Senado); internas **GO 19%** e **DF 20%** (a conferir) |
| CEST e cClassTrib (CBS/IBS) | Importadas de arquivo oficial: `erp:fiscal:reference cest --file=…` e `class-trib --file=…` |

Cada carga fica registrada (fonte, versão, data). Sem a tabela de NCM carregada, o cadastro aceita qualquer NCM de 8
dígitos (só confere o formato).

## 3. Regras fiscais

*Menu: Regras fiscais.* Cada regra trata de **um tributo** (CFOP, ICMS, ICMS-ST, IPI, PIS/COFINS ou CBS/IBS):

```
QUANDO (condições — vazio = qualquer)                    ENTÃO (resultado)
 tipo de operação, regime, UF origem/destino,      ──►   CST/CSOSN, alíquota, redução de base,
 interna/interestadual, destinatário, consumidor          diferimento, FCP, MVA, CFOP, PIS/COFINS,
 final, NCM (ou início), CEST, origem, produto…           CBS/IBS…
```

Com **vigência** (de/até), **fonte legal** e a marca **"conferida pelo contador"**.

**Quem decide quando várias regras servem?**

1. Regra da **empresa** vence regra da **plataforma**.
2. No mesmo nível vence a **mais específica**: produto > NCM mais longo > CEST > natureza da operação > tipo de
   operação > origem > natureza do item > UF destino > UF origem > interna/interestadual > destinatário > consumidor
   final > regime.
3. **Empate** é erro de configuração, mostrado com o nome das regras. O sistema nunca escolhe sozinho.

**Exemplo.** A plataforma tem "Venda tributada (GO): CST 00, alíquota automática". A empresa cria "Pão com redução:
NCM 1905, CST 20, redução de 30%". Na venda de pão vence a da empresa (mais específica e da empresa); nos demais
produtos vale a da plataforma.

**Regras-base já carregadas (GO e DF, todas "a conferir").**

- **ICMS:**
  - venda e bonificação tributadas;
  - devoluções;
  - transferência interna sem ICMS (CST 41) e interestadual com transferência do crédito;
  - remessas para conserto, demonstração e industrialização com suspensão.
- **PIS/COFINS:**
  - Simples/MEI no DAS;
  - Presumido 0,65%/3% na venda;
  - Real 1,65%/7,6% na venda e crédito na devolução.
- **CBS/IBS de 2026 (teste):** CBS 0,9% e IBS 0,1% nas vendas do Presumido e do Real.

**Natureza da operação**: venda, devolução de venda/compra, transferência, bonificação, remessas. Cada uma traz os
CFOPs (5102/6102 revenda, 5101/6101 produção, 6108 não contribuinte de outro estado, 5403/6403 com ST, 5405 já
tributado por ST…). A empresa pode criar as suas (ex.: "Venda balcão").

## 4. Simulador fiscal

*Menu: Simulador fiscal.* Escolha natureza, filial, produto, destinatário e data (e, se quiser, quantidade e preço).
O sistema mostra, para cada tributo: o resultado, **a regra que decidiu**, quantas regras serviam, **as condições que
a tornaram a mais específica**, a fonte legal e se está conferida. Com quantidade e preço, mostra também os valores e
a memória de cálculo. É a melhor forma de testar uma regra nova antes de vender.

## 5. Cálculo dos impostos

Feito item a item, em centavos, arredondando no centavo (meio para cima):

1. **Valor líquido** = produtos − desconto do item − parte do desconto do pedido (rateado entre os itens).
2. **IPI** = líquido × alíquota.
3. **ICMS** = base × alíquota. A base é o líquido + IPI (quando o comprador é consumidor final), com redução e
   diferimento quando a regra pede. **FCP** sobre a mesma base.
4. **ICMS-ST**: base = (líquido + IPI) × (1 + MVA), ou pauta × quantidade. ST = base × alíquota interna do destino −
   ICMS próprio. Nas vendas para outro estado a MVA é **ajustada** (Convênio ICMS 142/2018).
5. **DIFAL** (venda para consumidor final de outro estado): base única (não contribuinte) ou dupla (contribuinte).
6. **PIS/COFINS**: base = líquido − ICMS (Tema 69, se ligado).
7. **CBS/IBS** (2026): base = líquido − ICMS − PIS − COFINS (a conferir).

**Somam ao total da nota**: ST, FCP-ST e IPI. O ICMS próprio já está no preço. DIFAL e CBS/IBS de 2026 não somam.

**Exemplo (Lucro Real, venda de GO para contribuinte do DF, MVA 40%).** Item de R$ 100,00, sem IPI:

- ICMS interestadual: 12% × 100,00 = **R$ 12,00**.
- MVA ajustada: [(1 + 0,40) × (1 − 0,12) ÷ (1 − 0,20)] − 1 = **54%**.
- Base da ST: 100,00 × 1,54 = R$ 154,00.
- ST: 154,00 × 20% − 12,00 = **R$ 18,80**.
- PIS: (100,00 − 12,00) × 1,65% = **R$ 1,45**.
- COFINS: (100,00 − 12,00) × 7,6% = **R$ 6,69**.
- Total cobrado do cliente: 100,00 + 18,80 = **R$ 118,80**.

**No pedido de venda** (painel *Tributos*):

- O cálculo é refeito a cada vez que o rascunho é salvo.
- **Tributação incompleta** (falta regime, regra, alíquota…) deixa salvar o rascunho, mas **não confirma nem fatura**.
- **Faturar** recalcula na data do faturamento e **congela**: mudar uma regra depois não altera pedido faturado.
- Contas a receber e devoluções usam o total com ST/IPI.

## 6. Notas fiscais eletrônicas (NF-e e NFC-e)

*Menus: Emissor de notas, Notas fiscais; botão "Emitir NF-e / NFC-e" no pedido faturado.*

**Emissor de notas** (por filial):

- **Certificado A1** (.pfx + senha): o sistema confere a senha, a validade e se o CNPJ é da empresa. Fica
  **criptografado** e nunca aparece na tela nem na API. Avisa quando faltam 30 dias ou menos para vencer.
- **Certificado de teste**: botão que gera um certificado autoassinado (só homologação). Serve para testar XML,
  assinatura e DANFE sem um A1 real. A SEFAZ não o aceita.
- **Séries e próximo número** de NF-e e NFC-e (a numeração nunca volta para trás de uma nota já emitida).
- **CSC** (código de segurança da SEFAZ), obrigatório para NFC-e.

**Emitir**:

1. A nota é montada a partir do **pedido faturado**, com os impostos congelados. Usa o leiaute 4.00 já com os grupos
   de **CBS/IBS** da reforma.
2. É **assinada** com o A1 da filial e **validada no schema oficial** (XSD). A NFC-e ganha o **QR Code**.
3. O DANFE (NF-e) ou DANFCE (NFC-e) sai em PDF.

- Se faltar algum dado (NCM, IE, município, certificado…), a nota **não é criada e o número não é consumido**.
- **NFC-e** é só para **consumidor final**. Para contribuinte do ICMS, use NF-e.
- **Ambiente**: só **homologação** por enquanto. Em homologação, o nome do destinatário sai como a SEFAZ exige
  ("NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL").

**Situação da nota**: *Assinada (aguardando envio)* → (próxima etapa) *Autorizada*, *Rejeitada*, *Cancelada*…

**Ainda não faz (etapa 9.4B):** envio à SEFAZ, consulta, cancelamento, carta de correção, inutilização e
contingência. Depende do **A1 real**, do **credenciamento** da empresa na SEFAZ e do **CSC**. A **NFS-e** (serviços)
depende do motor de ISS (etapa 9.4C).

## 7. Notas de entrada (XML do fornecedor)

*Menu: Compras → Notas de entrada.* Módulos estoque + fiscal; permissões `purchases.view` / `purchases.manage`.

1. **Importar**: envie um ou vários `.xml`, ou um `.zip`. Cada nota é tratada à parte. São recusadas:
   - nota já importada;
   - nota para CNPJ que não é de uma filial da empresa;
   - XML que não é NF-e;
   - XML com DOCTYPE/ENTITY (proteção contra ataques).

   Se o fornecedor não existir, ele é **cadastrado com os dados da nota**.
2. **Vincular os itens** a produtos:
   - O sistema sugere pela **memória do fornecedor** ou pelo **código de barras**.
   - O **fator de conversão** diz quantas unidades suas há em uma unidade do fornecedor (caixa com 6 → 6).
   - O vínculo é lembrado para as próximas notas.
3. **Conferir com o pedido de compra**:
   - Se houver um só pedido em aberto do fornecedor, ele já vem vinculado.
   - A tela aponta: quantidade diferente, preço acima de 1%, item a mais e item que não veio.
   - Com divergência, a entrada pede confirmação e é feita pelo que veio na nota.
4. **Dar entrada**:
   - O pedido (ou uma compra nova) é recebido e o estoque entra com o **custo líquido dos créditos**.
   - As **contas a pagar** seguem as **duplicatas** da nota (o que faltar vence na emissão).

**Créditos e custo, por regime e uso do item:**

| | Simples/MEI | Presumido | Real |
|---|---|---|---|
| ICMS destacado (revenda e insumos) | — | crédito | crédito |
| IPI | — | só insumo industrial | só insumo industrial |
| PIS/COFINS 1,65% / 7,6% | — | — | crédito, **sem o ICMS na base** (Lei 14.592/2023) e sem ST |
| Uso e consumo | — | sem crédito | sem crédito |
| Ativo imobilizado | — | ICMS para o CIAP | ICMS para o CIAP |

**Custo do estoque** = produtos − desconto + frete + seguro + outras + IPI + ST − créditos.

- Produto monofásico ou com alíquota zero na entrada não gera crédito de PIS/COFINS.
- De fornecedor do Simples, o crédito de ICMS é o que ele informou na nota.

**Exemplo (Lucro Real, revenda).** Farinha de R$ 100,00, frete R$ 10,00, ICMS 12% (R$ 12,00):

- PIS: (110,00 − 12,00) × 1,65% = **R$ 1,62**.
- COFINS: (110,00 − 12,00) × 7,6% = **R$ 7,45**.
- Custo: 110,00 − 12,00 − 1,62 − 7,45 = **R$ 88,93**.

**Depois, com o A1:** buscar as notas direto na SEFAZ (distribuição DF-e) e manifestar o recebimento.

## 8. Próximas etapas

| Etapa | Conteúdo |
|---|---|
| 9.4B | Envio à SEFAZ pela fila, autorização, consulta, cancelamento, carta de correção, inutilização, contingência |
| 9.4C | NFS-e (motor de ISS) |
| 9.6 | Apurações: MEI, Simples (DAS), Presumido, **Lucro Real completo** (ICMS/IPI com CIAP, PIS/COFINS não cumulativo, IRPJ/CSLL com LALUR/LACS) |
| 9.7 | Arquivos SPED (EFD ICMS/IPI e EFD-Contribuições) |

## Pontos marcados para o contador conferir

- Alíquotas internas GO 19% e DF 20%; todas as regras-base de GO/DF.
- Base de CBS/IBS de 2026 e o método do DIFAL por UF.
- Base de crédito de PIS/COFINS na entrada (ICMS-ST fora).
- Tratamento de remessas (conserto, demonstração, industrialização) e transferências.

Decisões técnicas: ADRs [0010](../decisions/0010-fundacao-fiscal.md), [0011](../decisions/0011-motor-de-regras-fiscais.md),
[0012](../decisions/0012-calculo-de-tributos.md), [0013](../decisions/0013-documentos-eletronicos.md),
[0015](../decisions/0015-notas-de-entrada.md) · [Plano do motor fiscal](../fiscal/PLANO-MOTOR-FISCAL.md).
