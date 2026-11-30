# Loja na Rua — ERP SaaS White Label

Sistema de gestão (ERP) vendido como serviço, com **marca própria para cada revendedor** (White Label) e
**várias empresas** usando a mesma instalação, cada uma vendo só os próprios dados.

```
Plataforma (dona do sistema)
 └── Revendedores (vendem o ERP com a marca deles)
      └── Empresas (clientes que usam o ERP)
           └── Filiais (lojas / estabelecimentos, cada uma com CNPJ próprio)
```

## O que já funciona

| Área | O que faz |
|---|---|
| Acesso e segurança | Login, verificação em duas etapas (MFA), papéis e permissões, auditoria, isolamento entre empresas no banco |
| Revendedores e marca | Cadastro de revendedores, domínio próprio, cores e logotipo |
| Planos e cobrança | Planos com módulos e limites, assinaturas, faturas, suspensão por atraso |
| Cadastros | Clientes, fornecedores, produtos, unidades, categorias, formas e condições de pagamento, tabelas de preço, importação CSV |
| Estoque, vendas e compras | Estoque por filial, orçamentos, pedidos, faturamento, compras, devoluções, transferências, inventário |
| Financeiro | Contas a receber e a pagar, baixas, caixa, contas bancárias, fluxo de caixa, conciliação OFX |
| Fiscal | Regime tributário (MEI, Simples, Presumido, Real), regras por tributo, cálculo de impostos, NF-e e NFC-e (geração, assinatura, DANFE), notas de entrada por XML |
| PDV | Frente de caixa responsiva (celular, tablet, computador), leitor de código de barras, câmera, balança, NFC-e |

O andamento detalhado está em [`docs/CHECKLIST-MESTRE.md`](docs/CHECKLIST-MESTRE.md) e o resumo em [`docs/README.md`](docs/README.md).

## Como ligar o sistema (Docker)

Pré-requisito: Docker instalado. Na primeira vez, prepare o ambiente:

```bash
bash scripts/04-preparar-ambiente.sh   # cria o .env, os bancos e o papel restrito do banco
```

Depois, para ligar e desligar:

```bash
bash scripts/docker-subir.sh     # liga tudo
bash scripts/docker-parar.sh     # desliga a aplicação
```

| O quê | Endereço |
|---|---|
| Sistema (tela) | http://localhost:5174 |
| API | http://localhost:8003 |
| Painel do RabbitMQ | http://localhost:15672 |

Criar o administrador da plataforma (a senha é pedida sem aparecer na tela):

```bash
docker exec -it erp_api php artisan erp:create-admin seu@email.com
```

Mais detalhes em [`docs/guias/docker-app.md`](docs/guias/docker-app.md).

## Tecnologia

Laravel 13 (PHP 8.4) · PostgreSQL 17 · Redis · RabbitMQ · React 19 + TypeScript + Vite · Tailwind · Docker.

## Documentação

Comece por [`docs/README.md`](docs/README.md): índice, manuais de cada módulo, primeiros passos e guia de desenvolvimento.

## Regras do projeto

- Nenhum segredo no Git (senhas, certificados, chaves ficam no `.env` ou criptografados no banco).
- Toda regra de negócio tem teste automatizado.
- Valores em centavos; quantidades com casas decimais exatas (sem erro de arredondamento).
- Regras fiscais têm fonte legal e precisam ser conferidas por contador antes de uso em produção.
