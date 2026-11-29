# ADR 0022 – HUB de pagamentos: Mercado Pago, cobranças e baixa automática (Fase 10A)

Escopo definido com o usuário em 29/11/2026:
- **Primeiro provedor**: Mercado Pago.
- **O que cobrar**:
  - contas a receber das empresas;
  - faturas da plataforma;
  - Pix no PDV e maquininha (Point).
- **Onde o dinheiro cai**: **cada empresa na própria conta**. As faturas caem na conta de quem as vende: o revendedor
  (fatura de empresa) ou a plataforma (fatura de revendedor).
- **Confirmação**: **webhook + consulta de segurança**.
- Dividido em **10A**, que é esta fase, e **10B** (Pix no PDV e maquininha Point).

## Arquitetura

- Módulo `app/Modules/Payments`, com o código `pagamentos` no catálogo de módulos.
- **`PaymentGateway`** (interface) é a única porta para o provedor.
  - A implementação real é `MercadoPagoGateway`:
    - Pix e boleto (`bolbradesco`) pela API de pagamentos, com `X-Idempotency-Key` igual ao id da cobrança;
    - cartão pelo Checkout Pro (preferência → link, só cartão, até 12x; Pix e boleto excluídos para não haver
      pagamento em dobro).
  - Os erros se dividem em dois tipos:
    - `GatewayUnavailable` (sem resposta ou 5xx): tenta de novo.
    - `GatewayRejected` (4xx): a mensagem do provedor vai para o usuário.
  - Nos testes, `tests/Support/FakePaymentGateway`. A conferência da assinatura usa a do gateway real.
- **`payment_accounts`**: a conta de recebimento de quem vende (empresa, revendedor ou plataforma).
  - Access token e chave secreta do webhook ficam criptografados e nunca são devolvidos nem auditados.
  - Token vazio ao salvar mantém o guardado.
  - Token `TEST-…` é recusado em produção.
  - Na empresa, é obrigatória a **conta financeira** onde as baixas entram.
  - Salvar já testa a credencial (`/users/me`) e guarda o resultado.
- **`payment_charges`**: uma por Pix, boleto ou link. O **id da cobrança é a `external_reference`** no provedor,
  e só pagamentos com essa referência são aplicados.
  - Fica guardado o que o cliente precisa para pagar: QR e copia e cola, PDF e código de barras do boleto, link.
  - **Uma cobrança pendente por título ou fatura**: para trocar o meio, cancela-se a atual.
  - A cobrança exige o e-mail do pagador. O boleto exige também o CPF/CNPJ e o endereço.
  - Validade:
    - Pix: horas configuráveis (padrão 24 h);
    - boleto: o vencimento do título, ou N dias se ele já venceu;
    - link: 7 dias.

## Pagamento e baixa

- **Webhook** (`POST /api/v1/webhooks/payments/mercadopago/{conta}`, público, com limite de taxa):
  - **Só guarda o aviso** (`payment_webhooks`) e o põe na fila.
  - O worker, que roda como sistema e por isso passa pelo RLS:
    1. confere o `x-signature`: HMAC-SHA256 de `id:{data.id};request-id:{x-request-id};ts:{ts};` com a chave secreta;
    2. **consulta o pagamento no Mercado Pago** (nunca confia no conteúdo do aviso);
    3. aplica na cobrança.
  - Aviso com assinatura errada fica "rejected" e nada é aplicado. Aviso repetido não baixa de novo, porque a
    cobrança é travada e já está paga.
- **Consulta de segurança**: `erp:payments:sync`, a cada minuto.
  - Confere as cobranças pendentes cuja vez chegou: Pix a cada 2 min, link a cada 10 min, boleto a cada 60 min.
  - O link é consultado pela referência.
  - Cobre aviso perdido e servidor sem endereço público, como em desenvolvimento.
  - A `notification_url` só é enviada quando `APP_URL` é https.
- **Baixa automática**:
  - **Título**: baixa na conta financeira da conta de recebimento.
    - Principal = o menor valor entre o pago e o aberto; o que foi pago a mais entra como juros. Não há multa
      automática.
    - A tarifa do Mercado Pago fica registrada na cobrança.
  - **Fatura**: `BillingService::markPaid`, sem usuário, com meio pix, boleto ou cartão. A assinatura é reativada
    como na baixa manual.
  - **Se a baixa falhar** (por exemplo, título já baixado à mão): a cobrança fica "paga" com o aviso "faça a baixa
    manual". Nunca baixa em dobro.
- **Outros desfechos**:
  - Estorno ou chargeback no provedor: a cobrança vira "estornada", com aviso para estornar a baixa.
  - Pix ou boleto cancelado ou recusado: cancelada ou recusada.
  - Vencida sem pagamento: vencida. O boleto tem tolerância de compensação.

## Segurança

- **RLS**:
  - quem vende vê e altera as próprias contas e cobranças;
  - o **cliente da fatura** (a empresa ou o revendedor que paga) **só lê** a cobrança dele;
  - o revendedor vê as das suas empresas;
  - a plataforma vê tudo.
  - Testado em SQL direto com papel restrito.
- **Permissões**:
  - conta de recebimento: `finance.manage` (empresa) ou `billing.manage` (revendedor/plataforma);
  - cobrar título: módulos `financeiro` + `pagamentos` e `finance.manage`;
  - cobrar fatura: só quem vende a fatura (`billing.manage`).
- Toda criação, pagamento, cancelamento e estorno de cobrança entra na auditoria.

## Telas

- **Pagamentos** (empresa) e **Recebimento (Mercado Pago)** (revendedor/plataforma):
  - credenciais, ambiente (testes/produção), meios oferecidos, validade do Pix, prazo do boleto e conta financeira;
  - resultado do teste de conexão e endereço do webhook para colar no painel do Mercado Pago.
- **Contas a receber**: botão **Cobrar**, que gera o Pix, o boleto ou o link e mostra:
  - QR, copia e cola e botões de copiar;
  - consultar ("já foi pago?") e cancelar;
  - histórico das cobranças.
- **Faturas** (quem vende): o mesmo botão Cobrar.
- **Minha assinatura** (quem paga): botão **Pagar**, que mostra a cobrança gerada, só para ler.

## A conferir / fora da 10A

- Teste com as credenciais de teste do Mercado Pago e com o webhook cadastrado no painel. Para isso, o sistema
  precisa estar publicado em https.
- Lançar a tarifa do Mercado Pago como despesa.
- Multa e juros no boleto.
- Split ou subcontas.
- Pix no PDV e maquininha Point (**10B**).
- Outros provedores.
