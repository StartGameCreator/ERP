# Primeiros passos — do zero até a primeira venda com nota

Este roteiro leva uma instalação nova até uma empresa vendendo com NFC-e de teste. Cada etapa diz **quem** faz
(plataforma, revendedor ou empresa) e **onde** (menu).

## 0. Ligar o sistema (uma vez)

```bash
bash scripts/04-preparar-ambiente.sh      # cria .env, bancos e o usuário restrito do banco
bash scripts/docker-subir.sh              # liga API (8003), tela (5174), fila, agendador e bancos
docker exec -it erp_api php artisan erp:create-admin seu@email.com   # administrador da plataforma
docker exec erp_api php artisan erp:fiscal:reference all             # tabelas fiscais oficiais e regras-base
```

O último comando baixa a tabela de NCM (Siscomex) e os municípios (IBGE) e carrega CFOP, CST, alíquotas de ICMS e as
regras-base de Goiás e Distrito Federal. Pode ser repetido: o que já existe não é alterado.

Abra **http://localhost:5174** e entre com o administrador.

## 1. Plataforma: criar o revendedor e vender um plano a ele

| Passo | Menu | O que fazer |
|---|---|---|
| 1 | Revendedores | Cadastrar o revendedor (nome, documento, limite de empresas) |
| 2 | Revendedores → marca | Opcional: cores, logotipo, domínio próprio |
| 3 | Planos | Criar um plano **para revendedores**, marcando os módulos que ele poderá revender (ex.: estoque, financeiro, fiscal, pdv) |
| 4 | Assinaturas | Assinar o plano para o revendedor |
| 5 | Usuários | Convidar o administrador do revendedor (papel "Administrador do revendedor") — ele recebe um e-mail para criar a senha |

## 2. Revendedor: criar a empresa e liberar módulos

Entre com o usuário do revendedor.

| Passo | Menu | O que fazer |
|---|---|---|
| 1 | Planos | Criar um plano **para empresas** com os módulos desejados (só os que o plano do revendedor permite) |
| 2 | Empresas | Cadastrar a empresa (razão social, CNPJ, limites de usuários e filiais) |
| 3 | Assinaturas | Assinar o plano para a empresa — é isso que libera os módulos |
| 4 | Usuários | Convidar o administrador da empresa (papel "Administrador da empresa") |

## 3. Empresa: preparar para vender com nota

Entre com o administrador da empresa.

| Passo | Menu | O que fazer |
|---|---|---|
| 1 | Filiais | Para cada loja: **CNPJ** (mesma raiz da empresa), **inscrição estadual**, **UF** e **município**. Sem isso não há nota |
| 2 | Regime tributário | Escolher MEI, Simples (com os anexos), Presumido ou Real (com a forma de apuração do IRPJ) e a data de início |
| 3 | Pessoas | Clientes e fornecedores (dá para buscar pelo CNPJ e pelo CEP; ou importar CSV). Para nota: CPF/CNPJ, UF, município e indicador da IE |
| 4 | Produtos e serviços | Produtos com **NCM** (o sistema confere na tabela oficial), origem, tipo do item (revenda, matéria-prima…) e preço |
| 5 | Regras fiscais | Conferir as regras-base de GO/DF (marcadas "a conferir"). Criar exceções da empresa: benefícios, ST por NCM etc. |
| 6 | Simulador fiscal | Testar: filial + produto + cliente → ver CFOP, CST, alíquotas e qual regra decidiu |
| 7 | Emissor de notas | Instalar o **certificado A1** (ou gerar um **certificado de teste**), séries, próximo número e **CSC** (para NFC-e) |
| 8 | Contas e caixa (Financeiro) | Conferir as contas (o "Caixa" já vem criado) e abrir o caixa antes de vender no PDV |

## 4. Vender

**Pelo pedido (balcão de escritório / atacado)**

1. Pedidos de venda → Novo pedido → cliente, itens → Salvar. O painel **Tributos** mostra CFOP, impostos e a memória de cálculo.
2. Confirmar (reserva o estoque) → Faturar (baixa o estoque, congela os impostos, gera contas a receber).
3. No pedido faturado: **Emitir NF-e** ou **Emitir NFC-e** → XML e DANFE em "Notas fiscais".

**Pelo PDV (loja)**

1. Menu **PDV (frente de caixa)** → leia os produtos (leitor, câmera ou busca) → **Pagar** → escolha as formas de
   pagamento → **Finalizar venda**. A NFC-e sai junto. Veja o [manual do PDV](../modules/pdv.md).

## 5. Comprar

1. Compras → **Notas de entrada** → envie o XML (ou .zip) das notas dos fornecedores.
2. Vincule cada item a um produto (com o fator de conversão, ex.: caixa com 6) e confira com o pedido de compra.
3. **Dar entrada**: estoque com custo líquido dos créditos e contas a pagar pelas duplicatas da nota.

## Situações comuns

| Mensagem | O que fazer |
|---|---|
| "Módulo não incluído no seu plano" | O revendedor precisa incluir o módulo no plano da empresa e assinar de novo/trocar de plano |
| "Defina o regime tributário…" | Menu Regime tributário, com início antes da data da venda |
| "Nenhuma regra de ICMS para…" | A UF da filial não tem regra-base (hoje só GO e DF) — criar a regra da empresa |
| "A filial … não tem certificado digital A1" | Emissor de notas → instalar o A1 ou gerar o certificado de teste |
| "Abra o caixa antes de vender" | Financeiro → Contas e caixa → abrir o caixa da conta "Caixa" |
| "Informe o NCM do produto…" | Produtos → editar → NCM |
