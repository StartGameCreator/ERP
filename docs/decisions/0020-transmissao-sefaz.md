# ADR 0020 – Transmissão à SEFAZ, eventos e contingência (Fase 9.4B)

Escopo definido com o usuário em 29/11/2026:
- Ainda não há certificado A1 nem credenciamento. Por isso, **tudo é construído e testado com uma SEFAZ simulada**.
  Com o A1, falta só o teste em homologação.
- **Envio**: a NFC-e vai na hora, de forma síncrona, porque o cliente está no caixa. A NF-e vai pela fila (RabbitMQ).
- **Contingência**: NFC-e off-line, SVC e EPEC.
- **Eventos**: cancelamento, carta de correção, inutilização e status do serviço.

## Arquitetura

- **`SefazClient`** (interface) é a única porta para a SEFAZ.
  - Devolve o XML enviado e o recebido, sem interpretar.
  - Falta de comunicação lança `SefazUnavailable`, que é diferente de recusa.
  - A implementação real é `NfephpSefaz` (nfephp-org/sped-nfe, SOAP com o A1 da filial):
    - Escolhe a SVC (tpEmis 6/7) ou o Ambiente Nacional (EPEC) pela forma de emissão da nota.
    - Monta o XML de distribuição dos eventos (`Complements::toAuthorize`).
  - Nos testes, `tests/Support/FakeSefaz` é instalada para **todos** os testes, então nenhum fala com a SEFAZ real.
    Ela responde como a real: protNFe com o digVal e a chave da nota, retEvento, retInutNFe.
- **`SefazResponse`** lê os códigos:
  - 100, 150 e 120: autorizada.
  - 110, 205 e 301–303: denegada.
  - 103: recibo.
  - 105: em processamento.
  - 107: serviço em operação.
  - 108 e 109: paralisado, tratado como falta de comunicação.
  - 135, 136 e 155: evento registrado.
  - 102: inutilização homologada.
  - 204 e 539: duplicidade.
- **`DocumentTransmitter`** envia e aplica o retorno. **Nunca lança por causa da SEFAZ**: o resultado fica gravado na
  nota (situação, código, mensagem, tentativas, último erro e próxima tentativa).
  - Autorizada ou denegada: guarda o `nfeProc` (XML com o protocolo) e o protocolo.
  - Rejeitada: a nota fica "rejeitada". O pedido pode ganhar nova nota com o próximo número, e **o número rejeitado
    entra em "números a inutilizar"** (`fiscal_number_gaps`, pendente).
  - Duplicidade: consulta a chave e adota o que a SEFAZ tem.
  - Sem resposta: tenta de novo em 1, 5, 15, 30 e 60 minutos.
- **`TransmitDocumentJob`** (fila `fiscal`) faz uma tentativa por mensagem.
  - O agendador roda **`erp:fiscal:transmit` a cada minuto** e coloca na fila as notas pendentes cuja tentativa venceu.
  - Cada nota é reservada por 2 minutos, para não ir em dobro. Assim **nenhuma nota se perde** se a fila ou a SEFAZ
    caírem.
  - O worker agora consome as filas `fiscal,default`.

## Fluxos

- **NF-e**:
  1. A nota é assinada e vai para a fila.
  2. É enviada em lote assíncrono (indSinc 0) e volta um recibo (103).
  3. A consulta do recibo sai 5 s depois e devolve o protocolo.
- **NFC-e**:
  - Envio síncrono (indSinc 1) na hora da venda: o PDV já mostra o resultado.
  - **Se a SEFAZ não responde**, a nota é refeita em **contingência off-line**:
    - mesmo número, tpEmis 9 e nova chave;
    - nova assinatura e QR Code;
    - `xJust` "SEFAZ sem resposta no momento da venda".
  - O DANFCE sai impresso em contingência e a nota é enviada depois.
    - Se ao enviar vier 539 (a primeira tentativa tinha chegado), consulta a chave original e **adota a original**,
      descartando a de contingência.
    - A chave anterior e o XML original ficam guardados (`previous_access_key` e o evento `offline`).
  - O modo off-line também pode ser ligado à mão. Aí a NFC-e já nasce em contingência, sem tentar a SEFAZ.
- **SVC**: ligada por filial.
  - A UF define qual: GO usa a SVC-RS (tpEmis 7) e DF a SVC-AN (tpEmis 6).
  - As notas são emitidas e autorizadas pela SVC.
- **EPEC** (tpEmis 4):
  1. Registra o evento no Ambiente Nacional (136). A nota fica "em contingência" e pode circular.
  2. Quando a SEFAZ volta, é autorizada normalmente pelo agendador.
- **Forma de emissão**: entra no XML na montagem (`NFeBuilder`, parâmetro `emission`), conforme o emissor. Nada é
  ajustado depois da assinatura. A NFC-e nunca recebe SVC.

## Eventos

- **Cancelamento**:
  - Só para nota autorizada, com justificativa de 15 a 255 caracteres.
  - Prazo: **NF-e 24 h, NFC-e 30 min** da autorização — conferir com a UF.
  - Recusa da SEFAZ mantém a nota autorizada.
  - A venda não é desfeita automaticamente, e a tela avisa.
- **Carta de correção**:
  - Só para NF-e autorizada, com texto de 15 a 1000 caracteres.
  - Sequência de 1 a 20, contando só as registradas.
- **Inutilização**:
  - Faixa de série e números, com justificativa.
  - Recusa números usados (exceto os de notas rejeitadas) e números a partir do próximo da série.
  - Quando homologada, remove as pendências da faixa.
- **Status do serviço**: botão "Verificar SEFAZ" por modelo. Se a SEFAZ estiver fora, sugere a contingência certa.
- **XML do evento**: o XML de distribuição de cada evento (procEvento / procInutNFe) pode ser baixado.
- Contingência ligada ou desligada e cancelamento entram na auditoria.

## Telas

- **Notas fiscais**:
  - Situação com selo da contingência (off-line, SVC, EPEC).
  - Aviso de "sem resposta, nova tentativa automática".
  - Botões: Enviar agora, Consultar, Cancelar (justificativa) e CC-e.
  - Seção "Números a inutilizar".
- **Emissor de notas**: "SEFAZ e contingência", com a verificação e a ativação ou desativação por modelo.
- **PDV**: aviso quando a NFC-e sai em contingência off-line (imprimir e envio automático) ou é rejeitada.

## Fora desta fase

- **Teste em homologação real**: precisa do A1, do credenciamento em GO/DF e do CSC.
- EPEC para NFC-e (só SP) e cancelamento por substituição.
- Aviso de NFC-e off-line perto das 24 h.
- Desfazer a venda ao cancelar a nota; nota de devolução.
- Distribuição DF-e e manifestação (9.5).
- Prazos de cancelamento por UF.
