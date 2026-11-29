# 0028 — Apps SEUPOS, SEUPOS Food e SEUPDV como PWA (Fases 16 a 18)

Data: 29/11/2026 · Situação: aceita

## Contexto

O Prompt Mestre prevê três apps (`/apps/*`):

- **SEUPOS**: vender no celular e na maquininha;
- **SEUPOS Food**: o app do garçom;
- **SEUPDV**: frente de caixa que funciona off-line.

Apps nativos (React Native, Capacitor, Electron) exigiriam dependências novas, que só entram com aprovação do
usuário. A decisão foi tomada por mim, conforme a autonomia combinada, e registrada aqui.

## Decisão

- Os três apps são **PWAs** (aplicativos web instaláveis) servidos pelo mesmo frontend:
  - mesma origem e mesma sessão (Sanctum);
  - as mesmas telas e testes;
  - nenhuma dependência nova.
- **Instalação**: cada app tem o próprio manifesto em `frontend/public/apps/<app>/manifest.webmanifest`, com nome,
  ícone e tela inicial:

  | App         | Tela inicial |
  |-------------|--------------|
  | SEUPOS      | `/pdv`       |
  | SEUPOS Food | `/garcom`    |
  | SEUPDV      | `/caixa`     |

  - A tela do app liga o manifesto (`useAppManifest`) e mostra **"Instalar app"** quando o navegador oferece
    (Chrome, Edge e Android).
  - No iPhone/iPad, a instalação é pelo "Adicionar à Tela de Início".
- **Service worker** (`frontend/public/sw.js`, escrito à mão):
  - Na instalação, guarda o `index.html` e **todos** os arquivos do build. A lista `precache.json` é gerada por um
    plugin pequeno no `vite.config.ts`, para que qualquer tela, inclusive as carregadas sob demanda, abra sem
    internet.
  - Navegação: rede primeiro; sem rede, o `index.html` guardado.
  - **Nunca guarda a API**: os dados off-line do SEUPDV ficam no IndexedDB, controlados pelo próprio app (Fase 18).
  - Só é registrado no build de produção.
  - Verificado num navegador real (Chrome headless): com a rede desligada, o app recarrega e mostra as telas.
- **`/apps/*` no repositório** fica reservado para o empacotamento nativo, se o usuário aprovar, por exemplo
  Capacitor para publicar nas lojas ou usar recursos da maquininha (impressora interna, TEF).

## SEUPOS (Fase 16)

- O PDV (`/pdv`, tela cheia, pensado para celular) vira o SEUPOS instalável.
- **Cupom para impressora térmica** de 58 ou 80 mm (escolha lembrada no aparelho):
  - cabeçalho da empresa e da filial (CNPJ e endereço; `company` passou a vir no bootstrap do PDV);
  - itens, desconto, total, pagamentos, troco e operador.
  - Sem nota fiscal, sai como **"documento sem valor fiscal"**; com NFC-e, mostra o número e a situação (o DANFCE
    oficial continua o da SEFAZ).
  - Impressão por um iframe invisível (sem janela nem pop-up), com conteúdo escapado.
- Pix com QR e maquininha Point já estavam no PDV (Fase 10B).

## SEUPOS Food — app do garçom (Fase 17)

- Tela cheia em `/garcom`, instalável (manifesto `seupos-food`), para o celular do garçom.
- **Mesas** da filial, com o total e um selo com os itens **prontos para servir**; o cabeçalho soma os prontos.
  Atualiza a cada 10 s.
  - Mesa livre abre a comanda; mesa ocupada entra nela.
  - Comandas de balcão podem ser abertas e acessadas daqui.
- **Comanda**:
  - cardápio com busca e opções/adicionais (o mesmo diálogo da tela de comanda, agora em
    `features/food/OptionsDialog`);
  - itens com a situação na produção;
  - **Enviar** para a cozinha/bar;
  - **Pronto para servir** em destaque, com o botão **Entregue** (o item sai da tela da produção);
  - **Conta** (itens, serviço, total e por pessoa).
- O fechamento e o pagamento continuam no **caixa** (tela de comanda ou PDV): o garçom não recebe.
- A comanda aberta fica no endereço (`?tab=`), então o "voltar" do celular retorna às mesas.

## SEUPDV — caixa off-line (Fase 18)

- Tela cheia em `/caixa`, instalável (manifesto `seupdv`).
- **Dados no aparelho (IndexedDB)**, guardados sempre que há internet:
  - bootstrap do PDV (filiais, caixas abertos, formas de pagamento, empresa);
  - **catálogo inteiro**: produtos com preço, código de barras e unidade, de `GET /pos/catalog`.
  - Sem IndexedDB (testes), a memória.
- **Busca local** por código de barras ou código exato e, senão, parte do nome sem acento. Funciona igual com ou
  sem rede.
- **Venda**:
  - Com internet, vai direto ao servidor.
  - Se a rede cair (ou não houver), a venda vai para a **fila do aparelho**, com um código gerado ali
    (`client_ref`) e a hora em que aconteceu; o cupom sai como "sem valor fiscal".
  - Sem rede não há Pix com QR nem maquininha (só formas que não dependem do servidor).
- **Sincronização** (`POST /pos/sync`, até 50 por vez): ao voltar a internet, a cada 30 s e no botão
  "Sincronizar". Cada venda é tratada sozinha:
  - **criada**;
  - **já existente**: o mesmo `client_ref` nunca vira duas vendas (índice único por empresa; vale também para
    `POST /pos/sales`, então reenviar é seguro);
  - **recusada**, com o motivo (ex.: caixa fechado, estoque acabou sem permitir negativo, pagamento menor que o
    total). Vai para **"Vendas para conferir"**, com "Tentar de novo" (depois de resolver) e "Descartar" (com
    confirmação).
  - Uma recusada não trava as outras.
- **Sem nota fiscal na sincronização**: a NFC-e da venda off-line é emitida depois pelo pedido. A contingência
  off-line oficial (tpEmis 9) já existe no PDV on-line, mas depende do certificado A1 (pendente).
- **Sessão sem rede**: o aparelho lembra o último usuário logado. Se a checagem de sessão falhar **por falta de
  rede**, ele entra com esse usuário; sessão recusada pelo servidor ou "Sair" apagam essa lembrança e exigem login.
  O servidor continua validando tudo na sincronização.
- **Testado num navegador real** (build de produção, Chrome):
  1. abre on-line e baixa o catálogo;
  2. recarrega **sem internet** com o catálogo guardado;
  3. vende e guarda na fila, com troco correto;
  4. a internet volta e a venda é enviada sozinha.

## Fica para depois

- Empacotamento nativo e integração com impressoras/TEF das maquininhas (SDKs dos fabricantes; exigem
  dependências e homologação).
- NFC-e em produção (depende do certificado A1).
