# ADR 0015 – Notas de entrada por XML (Fase 9.5)

Escopo definido com o usuário em 28/11/2026: **upload do XML agora** (um ou vários, ou .zip) e busca automática na
SEFAZ (distribuição DF-e + manifestação do destinatário) quando houver o A1; **conferir com o pedido de compra, ou
gerar a compra** pela nota; **custo do estoque líquido dos créditos**.

- **Importação** (`NFeXmlParser`, PHP puro): nfeProc ou NFe, modelo 55. Recusa DOCTYPE/ENTITY (XXE, "billion laughs"),
  sem acesso à rede, até 2 MB por nota; .zip lido em memória (só .xml, até 200 por arquivo). Cada nota é tratada à
  parte: uma recusada não impede as outras. Recusa nota repetida (mesma chave na empresa) e nota cujo destinatário não
  é uma filial da empresa (pelo CNPJ). Marca nota sem protocolo de autorização.
- **Fornecedor** pelo CNPJ/CPF do emitente; se não existir, é cadastrado com os dados da nota (IE, endereço, optante
  do Simples pelo CRT).
- **Vínculo item → produto**: memória por fornecedor (`supplier_products`: código do fornecedor → produto + fator de
  conversão), depois pelo código de barras (GTIN). Fator = unidades nossas em 1 unidade do fornecedor (caixa com 6 → 6).
- **Créditos e custo** (`InboundCredits`, puro), pelo regime da empresa na data da nota e pelo tipo SPED do produto:
  - Simples/MEI: nenhum crédito.
  - ICMS (Presumido e Real): o destacado, ou o crédito do Simples do fornecedor.
  - IPI: só para insumo industrial.
  - PIS/COFINS (Real): 1,65% e 7,6% sem o ICMS na base (Lei 14.592/2023) e sem ST — leitura conservadora, a conferir;
    não há crédito para monofásico, alíquota zero ou isento na entrada.
  - Uso e consumo: sem crédito. Ativo imobilizado: o ICMS vai para o CIAP (apuração na 9.6).
  - CBS/IBS: registrados como crédito; em 2026 não alteram o custo.
  - Custo = produtos − desconto + frete + seguro + outras + IPI + ST − créditos.
  - Créditos ficam por item (`inbound_document_items.credits`) para as apurações e o SPED.
- **Conferência com o pedido**: um único pedido em aberto do fornecedor na filial é vinculado sozinho; a conferência
  aponta diferença de quantidade (na nossa unidade), de preço (acima de 1%), item a mais e item que não veio. Com
  divergência, a entrada exige confirmação explícita e é feita pelo que veio na nota.
- **Entrada**: o pedido vinculado (ou um pedido novo, origem "xml") recebe os itens da nota com o custo líquido unitário.
  O estoque entra pela filial com o custo médio. Contas a pagar saem das **duplicatas** da nota, e o que faltar para o
  vNF vence na emissão. O pedido guarda a chave da nota e o total a pagar. A memória de vínculos é atualizada.
- **Acesso**: módulos "fiscal" + "estoque"; `purchases.view` consulta e `purchases.manage` importa e dá entrada; RLS nas 3 tabelas.
- **Depois (com o A1)**: distribuição DF-e e manifestação do destinatário, reaproveitando o mesmo importador.
