# Manual do revendedor

Para quem revende o ERP com a **própria marca**: cria as empresas clientes, escolhe os módulos de cada uma e
acompanha a assinatura com a plataforma.

## Sua marca

**Marca** (menu):

- logotipo e favicon (PNG/JPG; sem SVG por segurança);
- cores principais e e-mail de suporte (respostas dos e-mails do sistema vão para ele);
- **domínio próprio** (ex.: `sistema.suaempresa.com.br`): crie o registro **DNS TXT** indicado na tela. A
  verificação é automática, de hora em hora.

Com o domínio verificado, seus clientes acessam pelo seu endereço e veem só a sua marca, inclusive nos e-mails.

## Marketing do seu domínio

Em **Marketing e rastreamento**:

- IDs do Google Analytics, Meta Pixel, TikTok etc. para as páginas públicas do **seu domínio**;
- verificação do Search Console/Bing (meta tag ou arquivo HTML); depois envie `https://seu-dominio/sitemap.xml`.

Cada empresa cliente pode pôr os pixels dela na **página de agendamento online**, onde o agendamento conta como
conversão.

## Empresas (seus clientes)

- **Empresas** → Nova:
  - dados da empresa (razão social, CNPJ, fuso horário);
  - limite de usuários e filiais;
  - **módulos** liberados (dentro do seu plano).
- O primeiro usuário da empresa recebe um **convite por e-mail** para criar a senha.
- A partir daí, a empresa configura filiais, produtos, regime fiscal etc. Ver
  [primeiros-passos.md](primeiros-passos.md).
- Suspender a empresa bloqueia o acesso dela, sem apagar dados.
- **Mapa de clientes**: suas empresas por estado e cidade.

## Módulos que você pode oferecer

| Módulo | Para quem |
|---|---|
| Estoque, compras e vendas | todo comércio |
| Financeiro | contas a pagar/receber, caixa, conciliação |
| Fiscal | NF-e, NFC-e, NFS-e, SPED (precisa do certificado A1 da empresa) |
| PDV | frente de caixa; SEUPOS (celular/maquininha) e SEUPDV (caixa que funciona sem internet) |
| HUB de pagamentos | Pix, link de pagamento e maquininha (Mercado Pago da própria empresa) |
| Food | restaurantes: mesas, comandas, cozinha, delivery, reservas, app do garçom |
| Agenda | salões, barbearias, estética: horários, agendamento online, lembretes |
| Clínicas | prontuário eletrônico, receitas e atestados, convênios |
| Pet | pet shop e veterinária: carteira de vacinação, banho e tosa |
| Agro | lavoura: safras, caderno de campo, custo por hectare |

## Sua assinatura

**Minha assinatura**: plano, faturas e pagamento (Pix ou cartão, quando disponível).

- A fatura vence alguns dias após o início do período.
- Depois de um prazo de carência sem pagamento, o acesso é suspenso até a regularização.

## Usuários da sua equipe

- **Usuários**: convide quem trabalha com você.
- **Papéis**: crie papéis com só o que cada um precisa (ex.: suporte só com "ver empresas").

## Apoio ao seu cliente

- Instalação dos apps:
  - no celular ou computador, abra `/pdv`, `/garcom` ou `/caixa` e toque em **Instalar app**;
  - no iPhone, use "Adicionar à Tela de Início".
- O **caixa off-line** precisa ser aberto uma vez com internet em cada computador, para baixar os produtos.
- Notas fiscais só saem com o **certificado A1** e o **CSC** da empresa cadastrados em Fiscal → Emissor.
