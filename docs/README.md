# Documentação do ERP

Linguagem simples primeiro; detalhes técnicos depois. Atualizado em 29/11/2026.

## Por onde começar

| Quero… | Leia |
|---|---|
| Entender o sistema em 5 minutos | [Visão geral](#visão-geral) (abaixo) |
| Ligar o sistema e cadastrar a primeira empresa | [Primeiros passos](guias/primeiros-passos.md) |
| Rodar em Docker | [Aplicação em Docker](guias/docker-app.md) |
| Instalar numa máquina nova | [Guia de instalação](guias/instalacao.md) |
| Publicar em produção | [Guia de implantação](guias/implantacao.md) |
| Programar no projeto | [Guia de desenvolvimento](guias/desenvolvimento.md) |
| Administrar a plataforma | [Manual administrativo](guias/manual-administrativo.md) |
| Revender com a minha marca | [Manual do revendedor](guias/manual-revendedores.md) |
| Ver as tabelas do banco | [Dicionário de dados](database/dicionario-de-dados.md) (gerado do banco) |

## Manuais por módulo

| Módulo | O que cobre |
|---|---|
| [Acesso e segurança](modules/acesso-e-seguranca.md) | Login, MFA, papéis, permissões, auditoria, isolamento entre empresas, revendedores e marca |
| [Cadastros](modules/cadastros.md) | Pessoas, produtos, unidades, categorias, pagamentos, tabelas de preço, importação CSV |
| [Estoque, vendas e compras](modules/estoque-vendas-compras.md) | Estoque por filial, orçamentos, pedidos, faturamento, compras, devoluções |
| [Financeiro](modules/financeiro.md) | Contas a receber/pagar, baixas, caixa, contas, fluxo de caixa, conciliação |
| [Fiscal](modules/fiscal.md) | Regime tributário, regras, cálculo de impostos, NF-e/NFC-e, notas de entrada |
| PDV — frente de caixa | [ADR 0014](decisions/0014-pdv-frente-de-caixa.md) |
| Planos e cobrança | [ADR 0006](decisions/0006-cobranca.md) |
| HUB de pagamentos (Mercado Pago, Pix, maquininha) | [ADR 0022](decisions/0022-hub-de-pagamentos.md) |
| Food (restaurantes) | [ADR 0023](decisions/0023-food-restaurantes.md) |
| Agenda e agendamento online | [ADR 0024](decisions/0024-agenda.md) |
| Clínicas (prontuário, convênios) | [ADR 0025](decisions/0025-clinicas.md) |
| Pet | [ADR 0026](decisions/0026-pet.md) |
| Agro (lavoura) | [ADR 0027](decisions/0027-agro.md) |
| Apps SEUPOS, garçom e SEUPDV off-line | [ADR 0028](decisions/0028-apps-pwa-seupos.md) |
| Backup, LGPD e segredos | [ADR 0029](decisions/0029-seguranca-operacional.md) |

## Visão geral

**Quem usa o sistema**

- **Plataforma** — a dona do sistema. Cadastra revendedores, vende planos a eles e mantém as regras fiscais-base.
- **Revendedor** — vende o ERP com a própria marca (nome, cores, logotipo, domínio) para as empresas clientes.
- **Empresa** — o cliente final. Tem filiais, usuários, cadastros, estoque, vendas, financeiro e fiscal.
- **Filial** — cada loja/estabelecimento da empresa. Estoque, caixa e notas fiscais são por filial.

**Módulos contratáveis.** O plano da empresa libera módulos: `estoque` (estoque, compras e vendas), `financeiro`,
`fiscal`, `pdv`, `pagamentos`, `food`, `agenda`, `clinicas`, `pet` e `agro`. Sem o módulo, o menu não aparece e a API responde "Módulo não incluído no seu plano".

**Permissões.** Cada usuário tem papéis (Administrador da empresa, Gerente, Funcionário…) e cada papel tem permissões
(ver, gerenciar, emitir notas, vender no PDV…). Detalhes em [Acesso e segurança](modules/acesso-e-seguranca.md).

**Isolamento.** Uma empresa nunca vê dados de outra: o filtro é feito na aplicação **e** no banco de dados
(Row Level Security do PostgreSQL). Tentar abrir um registro de outra empresa responde "não encontrado".

## Situação atual (resumo)

| Fase | Situação |
|---|---|
| 1 a 8 — ambiente, fundação, multiempresa, revendedores, cobrança, cadastros, estoque/vendas/compras, financeiro | Prontas em código |
| 9 — motor fiscal (regras, cálculo, NF-e/NFC-e, envio à SEFAZ, NFS-e, apurações, SPED) | Pronto em código; envio real depende do **certificado A1** e do contador |
| 10 — HUB de pagamentos (Mercado Pago) | Pronto em código; uso real depende das credenciais de cada empresa |
| 11 a 15 — Food, Agenda, Clínicas, Pet, Agro | Prontas em código |
| 16 a 18 — SEUPOS, app do garçom, SEUPDV off-line (PWAs) | Prontas em código (off-line testado no navegador) |
| Transversais — backup, LGPD, segredos, testes de segurança/financeiros, guias | Prontos |
| 19 e 20 — homologação geral e implantação | Parte sem dependências externas feita; o resto depende de A1, servidor e domínio |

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
0014 PDV · 0015 notas de entrada · 0016–0021 fiscal (apurações, SPED, SEFAZ, NFS-e) · 0022 pagamentos · 0023 Food ·
0024 Agenda · 0025 Clínicas · 0026 Pet · 0027 Agro · 0028 apps PWA · 0029 segurança operacional.

## Outros documentos

- [API (OpenAPI)](api/openapi.generated.yaml) — gerada das rotas por `php artisan erp:openapi` (260 caminhos).
- [Ambiente](architecture/ambiente.md) · [Filas e agendador](architecture/filas-e-agendador.md) · [Design tokens](design-tokens.md)
- [Auditoria de código de 28/11/2026](auditoria/AUDITORIA-2026-11-28.md)
