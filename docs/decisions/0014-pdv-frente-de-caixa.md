# ADR 0014 – PDV / frente de caixa (primeira versão, online e responsiva)

Pedido do usuário em 28/11/2026: PDV responsivo para vender e emitir pelo smartphone. Escopo escolhido: **online primeiro**
(o offline com sincronização fica para a Fase 18 — SEUPDV — sem refazer a tela); **NFC-e por padrão** (NF-e opcional para
cliente com CNPJ); entrada por **câmera do celular, leitor USB/Bluetooth, busca/atalhos e etiqueta de balança**;
**várias formas de pagamento com troco**.

- **Venda = pedido de venda do canal "pos"** criado, confirmado e faturado numa transação (`PosService`), reaproveitando
  preços, estoque e o cálculo/congelamento de tributos. Venda presencial: a tributação usa a UF da loja como destino.
- **Pagamentos** (`pos_payments`): várias formas; soma ≥ total; troco só do dinheiro. Com o módulo financeiro, exige
  **caixa aberto**: o dinheiro (líquido do troco) entra no caixa na hora (título baixado); Pix/cartão viram título a
  receber do dia para conciliação (integração com adquirente/Pix na Fase 10). Sem o financeiro, só registra os pagamentos.
- **Cliente**: CPF/CNPJ opcional (cria ou reaproveita a pessoa); sem documento, usa o "CONSUMIDOR FINAL" da filial
  (`branches.pos_customer_id`, na UF da loja).
- **NFC-e** gerada logo após a venda pelo `DocumentIssuer` (assinada, com QR Code). Se falhar (sem certificado, CSC…), a
  venda continua válida e a nota pode ser emitida depois pelo pedido. O envio à SEFAZ entra com a parte B da 9.4.
- **Etiqueta de balança** (EAN-13 interno): prefixo (padrão 2), código do produto nas posições 2–7 (dígitos
  configuráveis), valor nas 8–12 (preço em centavos ou peso em gramas, por empresa). Com preço: peso = preço ÷ preço/kg
  (3 casas, para cima) e um ajuste de desconto fecha o valor exato da etiqueta.
- **Tela** `/pdv` em tela cheia (sem menu lateral), mobile-first: busca com leitor e câmera (BarcodeDetector nativo,
  sem biblioteca nova — Chrome/Android), atalhos com os mais vendidos, carrinho com +/− ou peso, total e "Pagar" fixos
  embaixo; pagamento em folha inferior com notas rápidas e troco; tela de venda concluída com troco e DANFCE.
  Computador: duas colunas e atalhos de teclado (F2 busca, F4 pagar, "3*código" multiplica).
- **Acesso**: módulo "pdv" do plano + permissão nova `pos.sell` (administrador, gerente e funcionário).
