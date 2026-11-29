# ADR 0023 – Food: mesas, comandas, produção e fechamento (Fase 11A)

O escopo foi decidido sem pergunta, conforme a regra de autonomia do usuário (29/11/2026), pela opção mais útil para
um restaurante começar a operar. Fica para a 11B: delivery e balcão com endereço e taxa de entrega, integração com
iFood e outros marketplaces, reservas, e garçom pelo celular com app próprio.

## Modelo

- **Cardápio** = os próprios produtos.
  - `products.kitchen_station` define onde o item é preparado (cozinha, bar…; vazio = cozinha).
  - **Grupos de opções/adicionais** por produto (`product_modifier_groups` / `product_modifiers`):
    - mínimo e máximo de escolhas (ex.: "Ponto", escolha 1; "Adicionais", 0 a 3);
    - cada opção com acréscimo de preço.
  - A tela salva o conjunto todo de uma vez. As comandas guardam o nome e o preço das opções escolhidas, então editar
    o cardápio não muda o que já foi lançado.
- **Mesas** por filial (`food_tables`): número único na filial, criação em lote (de N a M), desativar em vez de
  apagar.
- **Comanda** (`food_tabs`):
  - número sequencial da empresa, com trava contra duplicidade;
  - mesa opcional (comanda avulsa de balcão com nome);
  - número de pessoas e taxa de serviço (padrão da empresa, `tenants.food_service_fee_pct`, 10%);
  - situação: aberta → fechada (com o pedido de venda) ou cancelada (com motivo).
- **Itens** (`food_tab_items`):
  - preço = preço do produto na tabela padrão + opções;
  - observação ("sem cebola");
  - estação;
  - situação: não enviado → na fila → preparando → pronto → entregue (ou cancelado).

## Regras

- **Opções**: cada grupo do produto respeita o mínimo e o máximo. Opção de outro produto é recusada.
- **Envio para a produção**: manda os itens "não enviados" (também dá para lançar e enviar no mesmo passo).
- **Cancelar item**:
  - item não enviado: cancela livre;
  - item já enviado: **exige motivo** e entra na auditoria.
  - A comanda só é cancelada sem itens em produção (cancele-os antes, com motivo).
- **Produção (KDS)**:
  - mostra os itens da estação, do mais antigo ao mais novo, com mesa ou comanda, opções e observação;
  - um toque avança a situação;
  - acima de 20 min, o card fica em destaque;
  - a tela atualiza a cada 5 s.
- **Conta**:
  - soma dos itens (sem os cancelados);
  - **taxa de serviço** opcional (o cliente pode recusar);
  - divisão por pessoas (arredonda para cima);
  - aviso de itens ainda na produção.
- **Fechamento = venda do PDV** (`PosService::sell`):
  - itens iguais (mesmo produto e preço) viram uma linha;
  - estoque, títulos, caixa, NFC-e e pagamentos funcionam como no PDV, **incluindo Pix com QR e maquininha** (10B).
  - **A taxa de serviço vai por fora da nota fiscal**: `sales_orders.service_fee_cents`, somada ao valor que os
    pagamentos precisam cobrir.
  - Os títulos do financeiro somam itens + taxa (a gorjeta entra como receita da venda; o repasse aos garçons fica a
    cargo da empresa).
- **Transferir**: troca a comanda de mesa, ou tira da mesa.

## Telas e acesso

- **Salão**:
  - mesas livres e ocupadas, com total e itens prontos, atualizando a cada 10 s;
  - comandas avulsas;
  - um toque abre ou entra na comanda.
- **Comanda**:
  - busca no cardápio e opções em diálogo, com quantidade e observação;
  - itens com situação;
  - enviar para a produção, conta (taxa e divisão), transferir;
  - fechar pelo mesmo diálogo de pagamento do PDV;
  - cancelar item e comanda.
- **Produção**: filial e estação.
- **Restaurante** (configuração): mesas, taxa de serviço e editor de opções por produto.
- **Acesso**:
  - módulo `food`;
  - operação: `pos.sell` (garçom e caixa);
  - configuração: `products.manage`.
- **RLS** em todas as tabelas novas, testado em SQL direto.

## 11B — Delivery, balcão (retirada) e reservas (29/11/2026)

- **Tipo da comanda** (`food_tabs.kind`): `table` (mesa ou avulsa no salão), `counter` (balcão), `delivery` e `takeout`
  (retirada).
  - A taxa de serviço só vale no salão (`table`); nos outros tipos a comanda nasce com 0%.
  - Delivery pede nome, telefone, rua e bairro; retirada pede só o nome.
- **Taxa de entrega**:
  - padrão por empresa (`tenants.food_delivery_fee_cents`, em Restaurante → Taxa de entrega), ajustável em cada pedido;
  - vai **por fora da nota**, como a taxa de serviço: `sales_orders.delivery_fee_cents`, somada ao que os pagamentos
    precisam cobrir e aos títulos.
- **Quadro de pedidos** (Delivery e retirada): recebido → em preparo → saiu para entrega (na retirada, "pronto para
  retirar") → entregue.
  - Enviar itens para a produção passa o pedido de "recebido" para "em preparo".
  - Ao sair, registra o entregador (opcional) e a hora; ao entregar, a hora da entrega.
  - O pedido segue no quadro pago ou não (pagamento na entrega ou antecipado); os entregues ficam visíveis até o fim
    do dia.
  - Delivery e retirada não aparecem nas comandas avulsas do salão.
- **Reservas** (`food_reservations`): nome, telefone, pessoas, data/hora, mesa opcional e observação.
  - A mesma mesa não aceita outra reserva a menos de 2 h; pessoas acima dos lugares da mesa é recusado.
  - **Acomodar** abre a comanda na mesa (a da reserva ou escolhida na chegada) com o nome e o número de pessoas.
  - Cancelar e "não compareceu" encerram a reserva; só reservas em aberto podem ser alteradas.
  - A lista do dia é pedida pelo intervalo do dia no fuso do navegador (o servidor roda em UTC).
- **Ficam para depois** (decisão minha, conforme a autonomia combinada): iFood e marketplaces (precisam de credenciais
  e homologação do parceiro), app do garçom (a tela atual já funciona no celular) e impressão na cozinha (depende de
  impressora/agente local).
