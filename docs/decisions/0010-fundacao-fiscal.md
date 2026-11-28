# ADR 0010 – Fundação fiscal (Fase 9.1)

Escopo definido com o usuário em 28/11/2026 (plano completo em `docs/fiscal/PLANO-MOTOR-FISCAL.md`).
Primeiras UFs atendidas: **Goiás (GO)** e **Distrito Federal (DF)**; as demais entram depois, sem mudar o mecanismo.

- **Tabelas oficiais da plataforma** (sem `tenant_id`, iguais para todas as empresas), todas com vigência e fonte legal:
  NCM (`fiscal_ncms`, importado do JSON do Portal Único Siscomex, com níveis 2–8 para a descrição hierárquica), CEST,
  municípios IBGE (API de localidades), CFOP, CST/CSOSN de ICMS, IPI, PIS/COFINS, cClassTrib de CBS/IBS e alíquotas de ICMS.
  Cada carga fica registrada em `fiscal_reference_imports` (o que entrou, de onde, versão, quando).
- **Comando** `php artisan erp:fiscal:reference {seed|ncm|municipalities|cest|class-trib|all} [--file=]`:
  `seed` grava as tabelas escritas à mão (`app/Modules/Fiscal/Data/reference.php`); NCM e municípios baixam da fonte
  oficial (ou leem `--file`); CEST e cClassTrib só por arquivo CSV oficial. Cada importação substitui a tabela inteira
  numa transação: arquivo inválido não apaga o que havia.
- **Alíquotas de ICMS** (`fiscal_icms_rates`): interestaduais 7%/12% (Res. Senado 22/1989) e 4% para importados de
  origem 1, 2, 3 e 8 (Res. Senado 13/2012), marcadas como conferidas; internas modais **GO 19%** (a partir de 01/04/2023)
  e **DF 20%** (a partir de 01/01/2024) marcadas `validated = false` até o contador conferir. Sem regra vigente na data,
  o `IcmsRateResolver` devolve nulo: o motor nunca inventa alíquota.
- **Perfil fiscal da empresa** (`tenant_fiscal_profiles`, RLS): regime **MEI, Simples (ME/EPP), Lucro Presumido ou Lucro
  Real** com vigência a partir do 1º dia de um mês; definir um novo encerra o atual na véspera e o histórico não é
  reescrito. CRT da NF-e, regime de PIS/COFINS e apuração do IRPJ/CSLL são **derivados** do regime:
  MEI → CRT 4; Simples → CRT 1 (ou 2 com sublimite excedido) e anexos obrigatórios; Presumido → CRT 3, cumulativo,
  trimestral; Real → CRT 3, não cumulativo, trimestral ou anual por estimativa (receita bruta ou balancete de suspensão/redução).
- **Filial = estabelecimento emissor**: CNPJ (válido, mesma raiz do CNPJ da empresa, único entre filiais), IE, IM, UF e
  município IBGE (precisa existir e ser da UF).
- **Produto**: NCM conferido na tabela oficial vigente, EX TIPI, tipo do item no SPED e cClassTrib.
  **Pessoa**: indicador da IE (indIEDest 1/2/9, coerente com a IE), consumidor final, optante do Simples, Suframa.
- **IE de GO e DF**: dígito verificador conferido, mas só como **aviso** (`fiscal_warnings`): um algoritmo desatualizado
  não pode impedir o cadastro de uma IE verdadeira. Demais UFs: só formato até serem implementadas.
- **Sem tabela carregada, vale só o formato** (NCM, município): o cadastro não trava por falta de importação.
- **Acesso**: consultas às tabelas oficiais para qualquer usuário autenticado; perfil fiscal com `tenant` e
  `fiscal.view`/`fiscal.manage` — não exige o módulo "fiscal", pois o regime é dado cadastral da empresa.
- **Pendências do lado do negócio**: contador conferir as alíquotas internas de GO/DF; arquivos oficiais de CEST e
  cClassTrib (CBS/IBS) para importar.
