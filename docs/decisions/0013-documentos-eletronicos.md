# ADR 0013 – Documentos fiscais eletrônicos (Fase 9.4, parte A)

Escopo definido com o usuário em 28/11/2026: ainda **sem certificado A1** (preparar tudo e ligar a SEFAZ quando o A1
chegar); **NF-e, NFC-e e NFS-e**; **eventos e contingência completos**; bibliotecas **nfephp-org/sped-nfe** (5.2) e
**nfephp-org/sped-da** (1.1) aprovadas. A etapa foi dividida:

- **A (esta):** emissor por filial, numeração, XML 4.00 com CBS/IBS, assinatura, validação no XSD, DANFE/DANFCE.
- **B:** envio à SEFAZ pela fila (autorização, consulta), cancelamento, carta de correção, inutilização e contingência
  (SVC-AN/SVC-RS para NF-e, offline para NFC-e, EPEC).
- **C:** NFS-e, que depende do motor de ISS (ainda não feito).

Decisões da parte A:
- **Emissor por filial** (`fiscal_emitters`): ambiente (só homologação nesta fase), série e próximo número da NF-e e da
  NFC-e, CSC da NFC-e e o certificado A1. O .pfx, a senha e o CSC são guardados com o cast `encrypted` (APP_KEY), ficam
  fora da serialização da API e fora da trilha de auditoria. Ao instalar, o A1 é aberto e conferido: senha, validade e
  raiz do CNPJ igual à da filial. Alerta quando faltam 30 dias ou menos para vencer.
- **Certificado de teste**: autoassinado no padrão ICP-Brasil (CNPJ no OID 2.16.76.1.3.3), só em homologação. Permite
  validar XML, assinatura e DANFE de ponta a ponta sem um A1 real; a SEFAZ não o aceita.
- **Numeração** atômica (`UPDATE … RETURNING`). Número só é consumido se a nota for gerada e validada: falha de
  cadastro, de XML ou de schema desfaz a transação. A numeração da série nunca volta para trás de uma nota emitida.
- **XML** (`NFeBuilder`) a partir do pedido **faturado** — valores vindos de `document_taxes` congelados no
  faturamento, nunca recalculados. Leiaute PL_010_V1.30 (NF-e 4.00 com os grupos IBSCBS da reforma). Em homologação, o
  nome do destinatário é o exigido pela SEFAZ; NFC-e só para consumidor final, com destinatário opcional. O vNF do XML
  tem de bater com o total do pedido.
- **Assinatura + XSD + QR Code** (`DocumentIssuer`) pela `Tools::signNFe` da NFePHP; a nota fica "assinada" (pronta
  para o envio da parte B). DANFE/DANFCE em PDF pela sped-da.
- **Permissão** nova `fiscal.issue` (emitir/cancelar/corrigir), separada de `fiscal.manage` (regras e emissor).
- **Ambiente**: as bibliotecas exigem as extensões `soap` e `gd`; foram adicionadas à imagem Docker (`gd` com WebP).
  O host precisa de `php8.4-soap` (instalação com sudo pelo usuário). Os testes do back-end rodam no contêiner por
  `scripts/testar-no-docker.sh`, que reaplica o ambiente do phpunit.xml; `tests/TestCase.php` recusa rodar fora de um
  banco `*_test` (proteção contra apagar o banco de desenvolvimento).
