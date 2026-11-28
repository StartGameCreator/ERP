# Cadastros

Cadastros pertencem à **empresa** e valem para todas as filiais. Exigem as permissões `people.*` / `products.*`.

## O que toda empresa nova já recebe

| Tabela | Itens |
|---|---|
| Unidades | UN, KG (3 casas), G, L (3 casas), ML, M (2 casas), CX, PC, H (2 casas) |
| Formas de pagamento | Dinheiro, Pix, Cartão de crédito, Cartão de débito, Boleto, Transferência |
| Condições de pagamento | À vista, 30 dias, 30/60, 30/60/90 |
| Tabela de preço | "Varejo" (padrão) |
| Financeiro | Plano de contas padrão e a conta "Caixa" (usados quando o módulo financeiro está no plano) |

As casas decimais da unidade valem em todo o sistema: em UN a quantidade é inteira; em KG aceita 3 casas (0,850 kg).

## Pessoas (clientes, fornecedores, transportadoras)

- Um cadastro único com **papéis**: cliente, fornecedor, transportadora (pode ter mais de um).
- **CPF/CNPJ** conferido pelos dígitos verificadores e único na empresa.
- **Buscar CNPJ** e **Buscar CEP** preenchem o formulário pela BrasilAPI (serviço público). Se o serviço falhar, o
  cadastro manual continua normalmente.
- **Dados fiscais** (para nota): UF, município (código IBGE), **indicador da IE** — 1 contribuinte do ICMS (exige IE),
  2 contribuinte isento, 9 não contribuinte —, consumidor final, optante do Simples (como fornecedor) e Suframa.
- A **inscrição estadual de GO e DF** tem o dígito verificador conferido. Se não conferir, aparece um **aviso** (não
  bloqueia: um algoritmo desatualizado não pode impedir uma IE verdadeira).

## Produtos e serviços

- **Código** único na empresa (sem diferenciar maiúsculas), nome, unidade, categoria (até 2 níveis), código de barras
  (GTIN, conferido), custo e preço de venda.
- **Dados fiscais** do produto:

| Campo | Para que serve |
|---|---|
| NCM | Classificação da mercadoria. Conferido na tabela oficial vigente; ao digitar, o sistema sugere |
| CEST | Usado em substituição tributária |
| Origem (0 a 8) | Nacional, importada… Importadas (1, 2, 3, 8) pagam 4% de ICMS entre estados |
| EX TIPI | Exceção da tabela do IPI, se houver |
| Tipo do item (SPED) | 00 revenda, 01 matéria-prima, 04 produto acabado, 07 uso e consumo, 08 imobilizado… Decide o CFOP (revenda × produção) e os créditos na compra |
| cClassTrib | Classificação da reforma tributária (CBS/IBS) |

- **Serviços** não têm estoque nem os dados fiscais de mercadoria.

## Filiais (estabelecimentos)

Cada filial é um estabelecimento: **CNPJ** (mesma raiz de 8 dígitos da empresa, sem repetir), **inscrição estadual**,
inscrição municipal, **UF** e **município**. Estoque, caixa e notas fiscais são por filial. Para o PDV, cada filial
tem o seu "CONSUMIDOR FINAL" (criado na primeira venda sem identificação).

## Tabelas de preço

- Uma tabela é a **padrão**. Cada tabela pode ter vigência (de/até) e preços por produto.
- O preço na venda vem da tabela escolhida (se vigente e com o item); senão, do preço base do produto.

## Importação CSV

Em Pessoas e Produtos: baixe o **modelo**, preencha (separador `;` ou `,`, UTF-8 ou o padrão do Excel), envie e veja a
**prévia** com linha, coluna e motivo de cada erro. A gravação é **tudo ou nada**: se houver erro, nada é gravado.
Limite: 5.000 linhas / 2 MB.

Decisão técnica: [ADR 0007](../decisions/0007-cadastros-base.md).
