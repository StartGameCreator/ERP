# Plano do Motor Fiscal (Fase 9)

Decisões do usuário em 28/11/2026:
- Regras **configuráveis** por empresa, apoiadas em **tabelas oficiais** pré-carregadas.
- **Cálculo + emissão em homologação** (NF-e, NFC-e, NFS-e); produção só após validação do contador.
- **Reforma tributária (CBS/IBS/IS) desde o início**, lado a lado com os tributos atuais.
- **Lucro Real completo**: PIS/COFINS não cumulativo, ICMS/IPI, IRPJ/CSLL (LALUR/LACS) e arquivos SPED.
- Atender **MEI, Simples Nacional (ME/EPP), Lucro Presumido e Lucro Real**.

> **Aviso importante.** Legislação tributária muda com frequência e varia por UF e município. O sistema
> implementa o **mecanismo** (regras com vigência, cálculo, memória de cálculo, apurações e arquivos);
> os **parâmetros** (alíquotas, benefícios, MVA, enquadramentos) devem ser conferidos por contador
> responsável. Cada regra guarda a fonte legal e a vigência. Nenhuma etapa vai para produção sem
> casos de teste validados com notas reais.

---

## Princípios do motor

1. **Regra com vigência e fonte.** Toda tabela/regra tem `vigente_de`/`vigente_ate` e referência legal. Um documento de março é sempre calculado (e recalculado) com as regras de março.
2. **Determinístico e explicável.** Mesma entrada → mesmo resultado. Cada tributo sai com **memória de cálculo**: base, reduções, alíquota, valor, regra aplicada e motivo da escolha.
3. **Snapshot no documento.** Os tributos calculados ficam gravados no item do documento; mudar uma regra depois não altera notas emitidas.
4. **Especificidade decide.** Entre várias regras aplicáveis, vence a mais específica (produto > NCM completo > prefixo de NCM > geral; UF destino definida > qualquer UF…); empate = erro de configuração apontado, nunca escolha silenciosa.
5. **Arredondamento** em centavos por item, conforme as regras de validação da NF-e (somatórios do total batem com os itens).
6. **Regime é histórico.** O regime da empresa (e o RBT12 no Simples) tem vigência; troca de regime no ano não reescreve o passado.
7. **Cobertura por casos reais.** Cada etapa termina com uma bateria de casos (entrada → impostos esperados) conferida pelo contador.

---

## Etapas

### 9.1 — Fundação fiscal (cadastros e tabelas oficiais)
- **Perfil fiscal da empresa (com vigência):** regime (MEI, Simples ME/EPP, Presumido, Real), CRT da NF-e, IE por UF (inclusive IE de substituto em outras UFs), IM, CNAE principal/secundários, município (IBGE).
  - Simples: anexos por atividade, RBT12 mensal, fator "r", sublimite estadual/municipal.
  - Presumido: percentuais de presunção por atividade; PIS/COFINS cumulativo.
  - Real: PIS/COFINS não cumulativo; IRPJ/CSLL anual por estimativa (receita bruta ou balancete de suspensão/redução) ou trimestral.
- **Filial = estabelecimento** (CNPJ próprio, IE própria, UF própria): a nota é emitida pela filial.
- **Produto fiscal:** NCM validado na tabela, EX TIPI, CEST, origem, tipo de item (SPED), unidade tributável e conversão, gênero, indicador de escala relevante, classificação tributária CBS/IBS (cClassTrib).
- **Pessoa fiscal:** contribuinte/isento/não contribuinte (indIEDest), consumidor final, regime do fornecedor (crédito de Simples), Suframa.
- **Tabelas oficiais** (carregadas com vigência e fonte): NCM/TIPI, CEST, CFOP, CST ICMS/IPI/PIS/COFINS, CSOSN, CST/cClassTrib de CBS/IBS, municípios IBGE, alíquotas interestaduais de ICMS (4%/7%/12%), códigos de serviço (LC 116 / NBS).

### 9.2 — Motor de regras tributárias
- **Natureza da operação** (venda, venda a consumidor final, devolução, transferência, remessa, bonificação, industrialização…).
- **Regra fiscal** = condições → resultado, com vigência, prioridade por especificidade e fonte legal.
  - Condições: regime do emitente, operação, UF origem/destino, tipo do destinatário, NCM (completo ou prefixo), CEST, produto, origem.
  - Resultado: CFOP; ICMS (CST/CSOSN, alíquota, redução de base, diferimento, isenção com motivo de desoneração); ST (MVA original/ajustada, pauta, alíquota interna do destino); FCP; DIFAL; IPI; PIS/COFINS (CST, alíquotas, monofásico, alíquota zero); ISS; CBS/IBS/IS (cClassTrib, alíquotas, reduções).
- **Simulador**: "se eu vender o produto X para o cliente Y saindo da filial Z hoje, qual a tributação e por quê?"

### 9.3 — Cálculo por item e por documento
- ICMS próprio (com redução, diferimento), ICMS-ST (MVA ajustada nas interestaduais), FCP e FCP-ST, DIFAL para não contribuinte (EC 87/2015) e para uso/consumo, IPI, PIS/COFINS (cumulativo, não cumulativo, monofásico), ISS (com retenção), CBS/IBS (alíquotas de teste de 2026 e cronograma de transição), Imposto Seletivo.
- Simples Nacional: CSOSN (101 com crédito ao adquirente, 102, 201/202 com ST, 500, 900), valores não destacados exceto as exceções (ST, IPI, DIFAL conforme o caso).
- Integração com orçamento/pedido/compra: tributos calculados por item, gravados no faturamento.
- Memória de cálculo visível na tela e na API.

### 9.4 — Documentos eletrônicos em homologação
- **Certificado A1** guardado criptografado por filial; alerta de vencimento.
- **NF-e (55) e NFC-e (65)**, layout 4.00 com os grupos de CBS/IBS das notas técnicas vigentes; assinatura, autorização, consulta, contingência (EPEC/offline NFC-e), cancelamento, carta de correção, inutilização; DANFE/DANFCE (QR Code com CSC).
- **NFS-e** (padrão nacional e/ou municipal, conforme o município).
- Biblioteca especializada para a comunicação com a SEFAZ (ex.: `nfephp-org/sped-nfe`), adicionada com sua aprovação nesta etapa.
- Fila (RabbitMQ) para envio/retorno; nenhuma nota "some" se a SEFAZ cair.

### 9.5 — Entradas (notas de compra)
- Importação do XML da NF-e do fornecedor (upload e, depois, manifestação/distribuição DF-e).
- Vínculo item do fornecedor ↔ produto, conversão de unidade, CFOP de entrada e CST de crédito.
- Créditos: ICMS, IPI, PIS/COFINS não cumulativo (com natureza do crédito), CBS/IBS.

### 9.6 — Apurações mensais/trimestrais
- **MEI:** DAS fixo e limite anual (acompanhamento).
- **Simples Nacional:** RBT12, alíquota efetiva por anexo, fator "r", segregação de receitas (ST, monofásico, exportação), cálculo do DAS e partilha.
- **Lucro Presumido:** PIS/COFINS cumulativo; IRPJ/CSLL trimestral por presunção (+ adicional).
- **Lucro Real:**
  - ICMS e IPI: débitos × créditos, ST, DIFAL/FCP, ajustes, saldo credor transportado; **CIAP** (1/48 avos com índice de saídas tributadas).
  - PIS/COFINS não cumulativo: débitos, créditos por natureza (art. 3º das Leis 10.637/02 e 10.833/03), rateio proporcional por tipo de receita, saldo credor.
  - IRPJ/CSLL: estimativa mensal (receita bruta × presunção, ou balancete de suspensão/redução) ou trimestral; adicional de 10%; **LALUR/LACS** Parte A (adições, exclusões) e Parte B (saldos controlados); compensação de prejuízo/base negativa limitada a 30%.
  - CBS/IBS: débitos × créditos (não cumulatividade ampla), conforme a fase de transição.

### 9.7 — Arquivos SPED
- **EFD ICMS/IPI** e **EFD-Contribuições** gerados das notas e apurações, validados no PVA da Receita antes de considerar pronto.
- ECD/ECF dependem de contabilidade completa (plano de contas contábil, lançamentos): etapa futura.

---

## O que é necessário do lado do negócio
1. **Contador responsável** para validar as regras e os casos de teste de cada etapa.
2. **UFs e municípios** onde as empresas operam (para carregar alíquotas internas, FCP, regras de DIFAL e ISS).
3. **Notas reais de exemplo** (XML) de cada regime e situação: venda dentro e fora do estado, ST, consumidor final, devolução, serviço.
4. **Certificado A1 de homologação** (ou de uma empresa real, usado só em homologação) e credenciamento da empresa na SEFAZ da UF (e CSC para NFC-e) — necessário a partir da 9.4.

## Testes
- Cada etapa: testes automatizados de unidade (cálculo puro) e de integração (API), mais a **bateria de casos de referência** (`tests/Fiscal/Cases`) em que cada caso é uma nota real conferida pelo contador.
- Emissão: testes contra o ambiente de homologação da SEFAZ (manual/agendado, fora da suíte rápida).
