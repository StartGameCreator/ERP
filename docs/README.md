# Documentação do ERP

Linguagem simples primeiro; detalhes técnicos depois. Atualizado em 28/11/2026.

## Por onde começar

| Quero… | Leia |
|---|---|
| Entender o sistema em 5 minutos | [Visão geral](#visão-geral) (abaixo) |
| Ligar o sistema e cadastrar a primeira empresa | [Primeiros passos](guias/primeiros-passos.md) |
| Saber o que significa CFOP, CST, ST, DIFAL… | [Glossário fiscal](guias/glossario-fiscal.md) |
| Programar no projeto | [Guia de desenvolvimento](guias/desenvolvimento.md) |
| Rodar em Docker | [Aplicação em Docker](guias/docker-app.md) |

## Manuais por módulo

| Módulo | O que cobre |
|---|---|
| [Acesso e segurança](modules/acesso-e-seguranca.md) | Login, MFA, papéis, permissões, auditoria, isolamento entre empresas, revendedores e marca |
| [Cadastros](modules/cadastros.md) | Pessoas, produtos, unidades, categorias, pagamentos, tabelas de preço, importação CSV |
| [Estoque, vendas e compras](modules/estoque-vendas-compras.md) | Estoque por filial, orçamentos, pedidos, faturamento, compras, devoluções |
| [Financeiro](modules/financeiro.md) | Contas a receber/pagar, baixas, caixa, contas, fluxo de caixa, conciliação |
| [Fiscal](modules/fiscal.md) | Regime tributário, regras, cálculo de impostos, NF-e/NFC-e, notas de entrada |
| [PDV — frente de caixa](modules/pdv.md) | Venda no balcão pelo celular ou computador, pagamento, troco, NFC-e |
| Planos e cobrança | [ADR 0006](decisions/0006-cobranca.md) |

## Visão geral

**Quem usa o sistema**

- **Plataforma** — a dona do sistema. Cadastra revendedores, vende planos a eles e mantém as regras fiscais-base.
- **Revendedor** — vende o ERP com a própria marca (nome, cores, logotipo, domínio) para as empresas clientes.
- **Empresa** — o cliente final. Tem filiais, usuários, cadastros, estoque, vendas, financeiro e fiscal.
- **Filial** — cada loja/estabelecimento da empresa. Estoque, caixa e notas fiscais são por filial.

**Módulos contratáveis.** O plano da empresa libera módulos: `estoque` (estoque, compras e vendas), `financeiro`,
`fiscal`, `pdv` e outros futuros. Sem o módulo, o menu não aparece e a API responde "Módulo não incluído no seu plano".

**Permissões.** Cada usuário tem papéis (Administrador da empresa, Gerente, Funcionário…) e cada papel tem permissões
(ver, gerenciar, emitir notas, vender no PDV…). Detalhes em [Acesso e segurança](modules/acesso-e-seguranca.md).

**Isolamento.** Uma empresa nunca vê dados de outra: o filtro é feito na aplicação **e** no banco de dados
(Row Level Security do PostgreSQL). Tentar abrir um registro de outra empresa responde "não encontrado".

## Situação atual (resumo)

| Fase | Situação |
|---|---|
| 1 a 8 — ambiente, fundação, multiempresa, revendedores, cobrança, cadastros, estoque/vendas/compras, financeiro | Prontas em código; falta conferência no navegador com usuários reais |
| 9 — motor fiscal | 9.1 fundação · 9.2 regras · 9.3 cálculo · 9.4A NF-e/NFC-e (geração, assinatura, DANFE) · 9.5 notas de entrada: **prontas**. Faltam 9.4B (envio à SEFAZ), 9.4C (NFS-e), 9.6 (apurações), 9.7 (SPED) |
| PDV (antecipado) | Primeira versão online e responsiva pronta |
| 10 a 20 | Não iniciadas (HUB de pagamentos, verticais, PDV offline, homologação, implantação) |

Lista completa: [CHECKLIST-MESTRE.md](CHECKLIST-MESTRE.md). Plano do fiscal: [fiscal/PLANO-MOTOR-FISCAL.md](fiscal/PLANO-MOTOR-FISCAL.md).

## O que depende do lado do negócio

1. **Contador** para conferir as regras fiscais-base de GO e DF e os casos de teste.
2. **Certificado digital A1** e credenciamento na SEFAZ (GO/DF) para enviar notas — e o **CSC** para NFC-e.
3. **Notas reais de exemplo** (XML) para validar cálculos e entradas.
4. No servidor/host: `sudo apt install php8.4-soap` (a extensão já está na imagem Docker).

## Decisões registradas (ADR)

Cada decisão importante tem um registro curto em [`decisions/`](decisions/): 0001 ambiente · 0002 autenticação ·
0003 RabbitMQ · 0004 front-end · 0005 multiempresa · 0006 cobrança · 0007 cadastros · 0008 estoque/vendas/compras ·
0009 financeiro · 0010 fundação fiscal · 0011 regras fiscais · 0012 cálculo de tributos · 0013 NF-e/NFC-e ·
0014 PDV · 0015 notas de entrada.

## Outros documentos

- [API (OpenAPI)](api/openapi.yaml) — gerada por `php artisan erp:openapi`.
- [Ambiente](architecture/ambiente.md) · [Filas e agendador](architecture/filas-e-agendador.md) · [Design tokens](design-tokens.md)
- [Auditoria de código de 28/11/2026](auditoria/AUDITORIA-2026-11-28.md)
