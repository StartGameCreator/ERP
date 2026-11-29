# ADR 0021 – ISS, retenções e NFS-e no Padrão Nacional (Fase 9.4C)

## Escopo

Definido com o usuário em 29/11/2026:
- **Só o Padrão Nacional** da NFS-e: DPS enviada à API do Sistema Nacional, com o mesmo A1.
  - Os provedores municipais antigos ficam para quando houver município fora do padrão.
- **No mesmo pedido, nota separada**: as mercadorias vão na NF-e/NFC-e e os serviços na NFS-e.
- **Retenções**:
  - ISS retido pelo tomador;
  - PIS/COFINS/CSLL (4,65%);
  - IRRF (1,5% ou 1%);
  - INSS (11%).
- **Cadastro**: o código do serviço fica no produto e a alíquota do ISS no motor de regras.
  - A plataforma semeia Goiânia e Brasília a 5% (a conferir).
  - Cada empresa cria as suas exceções.

## Cadastro

- O **serviço** (produto do tipo "serviço") recebe:
  - o item da lista da LC 116 (`service_code`, ex.: 17.01);
  - o código de tributação nacional (`national_tax_code`, cTribNac, 6 dígitos);
  - a NBS;
  - as **retenções federais** que sofre quando o tomador é PJ, escolhidas com o contador e com uma alíquota de IRRF só.
  - Produto (mercadoria) não aceita esses campos.
- **Regras de ISS** (`tax = iss`):
  - Duas condições novas:
    - município de incidência (IBGE), com peso 2^15;
    - item da LC 116, com peso 2^16.
    - Os dois vencem qualquer condição de mercadoria; o produto continua no topo.
  - Resultado:
    - alíquota de 0% a 5%;
    - tribISSQN (1 tributável, 2 imunidade, 3 exportação, 4 não incidência);
    - retenção pelo tomador (nunca, quando o tomador é PJ, ou sempre);
    - redução da base.
- **Emissor**: série e numeração da DPS por filial. O número nunca volta para trás de uma DPS emitida.

## Cálculo (motor da 9.2/9.3)

- O contexto do item de serviço tem natureza `service`, sem NCM.
- **Município de incidência**:
  - regra geral: o do estabelecimento prestador;
  - nos itens do art. 3º da LC 116 (com a LC 157/2016), o do tomador, como aproximação do local da prestação.
- **Determinação**:
  - ISS (obrigatório), PIS/COFINS (as regras de venda já existentes) e CBS/IBS.
  - Sem CFOP, ICMS e IPI.
- **Cálculo**:
  - ISS = base × alíquota, com base = valor líquido − redução.
  - **Simples/MEI**: o ISS vai no DAS, sem destaque.
    - Quando o tomador retém, usa a alíquota da regra; a empresa informa a efetiva.
  - **Retenções na fonte** (tomador PJ):
    - PIS 0,65% + COFINS 3% + CSLL 1%;
    - IRRF 1,5% ou 1%;
    - INSS 11%.
    - São **dispensadas quando o valor é de até R$ 10,00**. PIS/COFINS/CSLL são avaliados juntos.
    - Optante do Simples não sofre PIS/COFINS/CSLL nem IRRF; o INSS vale para todos (conferir os anexos).
  - Nada soma ao total do pedido. O que é retido vai para `sales_orders.withheld_cents`, e **o título a receber é o
    total menos as retenções**.
- A tela de tributos do pedido mostra "retido pelo tomador … · a receber …".

## Emissão

- **NF-e/NFC-e só com as mercadorias**: o total do XML confere com as mercadorias do pedido.
  - Pedido só de serviços recusa NF-e/NFC-e e indica a NFS-e.
- **NFS-e** (`Nfse\NfseIssuer`, `fiscal_documents.model = 99`):
  - Uma nota por cTribNac, porque a NFS-e nacional tem um único serviço por nota.
  - **DPS 1.00** (`DpsBuilder`):
    - `Id` = DPS + município + tipo de inscrição + CNPJ + série + número.
    - Prestador com o regime (opSimpNac / regApTribSN).
    - Tomador com CNPJ/CPF e endereço nacional.
    - Local da prestação e cServ (cTribNac, descrição, NBS).
    - vServ e desconto incondicionado.
    - tribMun:
      - tribISSQN;
      - tpRetISSQN 1 não retido / 2 retido;
      - pAliq só no Simples com retenção; nos demais, a alíquota vem do parâmetro do município no sistema nacional.
    - tribFed: PIS/COFINS com tpRetPisCofins, vRetCP (INSS), vRetIRRF e vRetCSLL.
  - **Assinatura** XMLDSig no `infDPS`, com RSA-SHA256 (sped-common `Signer`).
  - **Envio** síncrono pela API (`NfseNacionalClient`, TLS mútuo com o A1):
    - homologação = "produção restrita";
    - a DPS vai compactada (GZip) em Base64 dentro do JSON.
  - **Respostas**:
    - 201: guarda a chave (50 dígitos), o XML da NFS-e e o nNFSe.
    - 4xx: rejeitada, com os códigos de erro; o pedido pode emitir de novo.
    - Sem resposta ou 5xx: fica assinada e o agendador `erp:fiscal:transmit` reenvia. Não há contingência na NFS-e
      nacional.
  - **Cancelamento**: evento 101101 (pedRegEvento), com o motivo (1 erro na emissão, 2 serviço não prestado, 9 outros) e
    a justificativa, assinado em `infPedReg`.
  - **DANFSe**: o PDF gerado pelo Ambiente Nacional.
- **Testes**: todos usam a API nacional simulada (`tests/Support/FakeNfse`).

## Apuração

- **ISS próprio** (Presumido e Real), por filial: **uma guia por município de incidência**.
  - Valor: o ISS das vendas faturadas no mês, **sem o ISS retido** (esse é recolhido pelo tomador).
  - Vencimento: dia 10 do mês seguinte (conferir em cada município).
  - Há aviso quando o ISS é devido a outro município.
- No Simples o ISS continua no DAS.

## A conferir

- Os leiautes foram feitos conforme o manual da NFS-e nacional, mas **não foram validados contra o XSD oficial nem na
  produção restrita**, que exigem o A1 e o credenciamento:
  - campos e ordem da DPS e do evento;
  - algoritmo da assinatura;
  - URLs e nomes dos campos JSON.
- As alíquotas por item em Goiânia e no DF, e a retenção pela lei municipal.
- O prazo do ISS.
- A dispensa de R$ 10,00 por tributo.
- A lista de itens com incidência no local da prestação.

## Fora desta fase

- Provedores municipais (ABRASF etc.).
- NFS-e de substituição.
- Intermediário.
- Construção civil (obra/CNO).
- Retenções sofridas como crédito na apuração do IRPJ/CSLL/PIS/COFINS.
- ISS retido deduzido do DAS.
- Bloco A da EFD-Contribuições (serviços).
- ISS como tomador (compras de serviço).
- Importação/exportação de serviços.
