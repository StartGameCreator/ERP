# CHECKLIST MESTRE — fonte única de verdade

Legenda: [x] feito e validado · [~] parcial (o que falta está descrito) · [ ] pendente · (→ pacote) onde será entregue.
Regra: uma fase só é marcada CONCLUÍDA quando TODOS os seus itens estão [x]. Cada pacote entregue atualiza este arquivo.

## Ordem de execução
Fase 1 ✔ → Fase 2 ✔ → Fase 3 ✔ (RLS ativo em 28/11) → Fase 4 ✔ → Fase 5 ✔ → Fase 6 ✔ → Fase 7 ✔ → Fase 8 ✔ (falta conferir no navegador) → Fase 9 ✔ em código (motor fiscal; o que falta depende do A1/contador) → Fase 10 ✔ em código (HUB de pagamentos, Mercado Pago) → Fase 11 ✔ em código (Food; iFood, app do garçom e impressão ficam para depois) → Fase 12 ✔ em código (Agenda; WhatsApp automático e sinal online ficam para depois) → Fase 13 ✔ em código (Clínicas; TISS XML e assinatura ICP-Brasil ficam para depois) → Fase 14 ✔ em código (Pet) → Fase 15 ✔ em código (Agro: lavoura) → Fase 16 ✔ em código (SEUPOS) → Fase 17 ✔ em código (app do garçom) → Fase 18 ✔ em código (SEUPDV off-line) → Fase 19 [~] (homologação sem A1 feita) → Fase 20 [~] (imagem, CI e guia prontos; servidor/domínio pendentes).

---
## FASE 1 — Ambiente [x] CONCLUÍDA (23/23)

## FASE 2 — Fundação e identidade visual [x] CONCLUÍDA (e2e com usuários reais em 29/11/2026)
Validação 28/11/2026: back-end 56/56 testes · front-end 50/50 testes · lint 0 · build OK · RabbitMQ OK
### A. Back-end
- [x] 1 Laravel 13 · [x] 2 PostgreSQL · [x] 3 migrations · [x] 4 Eloquent · [x] 5 Sanctum
- [x] 6 API /api/v1 · [x] 7 erros globais · [x] 8 respostas JSON padronizadas
- [x] 9 Logs — canais app/security/audit + eventos (validado 28/11)
- [x] 10 Auditoria · [x] 11 Estrutura modular
- [x] 12 Filas — worker, jobs, agendador (validado 28/11; contêineres erp_queue/erp_scheduler)
- [x] 13 Redis
- [x] 14 RabbitMQ — driver 15.0.x (o 14.5 é incompatível com Laravel 13.7+); `erp:queue:check` OK em 28/11
- [x] 15 OpenAPI — `php artisan erp:openapi` → docs/api/openapi.generated.yaml (22 caminhos)
### B. Autenticação
- [x] Login · [x] Logout · [x] Recuperação de senha · [x] Alteração de senha · [x] Verificação de e-mail
- [x] Sessões — registro, listagem, encerramento (validado 28/11)
- [x] Controle de dispositivos — tokens + sessões (validado 28/11)
- [x] MFA · [x] Proteção contra tentativas · [x] Middleware · [x] SPA (cookie) e mobile (token)
### C. Banco de dados
- [x] 12 migrations em UUID · [x] FKs e índices · [x] testes de migrations e relacionamentos
### D. Front-end
- [x] React/TS strict/Vite/Router/Query/Axios/Zustand/RHF/Zod/Tailwind/Lucide
- [x] Login · [x] Recuperação · [x] Dashboard · [x] Menu lateral · [x] Barra superior · [x] Perfil · [x] Configurações · [x] Tema claro/escuro
- [x] Área de notificações — alertas de segurança em fila (validado 28/11)
### E. Componentes (18) [x] criados · [x] estados cobertos por teste (2C)
### F. Design tokens [x]
### G. Testes
- [x] Autenticação · [x] Rotas protegidas · [x] API · [x] Validação · [x] Persistência · [x] Permissões · [x] Tema
- [x] Layout responsivo — varredura com usuários reais (login pela tela) em celular 390px, tablet 820px e desktop 1366px: todas as 54 telas sem erro e sem rolagem horizontal (scripts/homologacao-telas.cjs, VIEWPORT=…)
- [x] Testes das telas: Perfil, MFA, Sessões/Dispositivos, Configurações, Auditoria, Dashboard, Notificações (50 testes front verdes)
### Pendências extras da Fase 2
- [x] Mensagens de validação em português (lang/pt_BR)
- [x] Pacote do front-end — code-splitting por página: 598 kB → 266 kB
- [x] Commit limpo do repositório (branch ambiente/docker-e-marca)
- [ ] Atualizar symfony/http-kernel, mailer e routing (5 avisos do `composer audit`)

## FASE 3 — Multi-tenancy e White Label [~] 3A e 3B PRONTAS · RLS ativo · falta conferir no navegador com usuários reais
Decisão: docs/decisions/0005-multi-tenancy.md · Validação 28/11/2026: 119 testes back-end verdes (63 novos da 3A)
- [x] 1 Proprietário principal (administrador da plataforma vê e gerencia tudo)
- [x] 2 Revendedores (API; criar/alterar e limites só pela plataforma)
- [x] 3 Empresas (API; revendedor cria/suspende; empresa edita só dados cadastrais)
- [x] 4 Filiais (API; matriz única; código único por empresa)
- [x] 5 Domínios personalizados (revendedor cadastra; só a plataforma verifica)
- [x] 6 Marcas independentes · [x] 7 Logotipos (PNG/JPG/WebP, SVG recusado) · [x] 8 Cores (hex + contraste AA) · [x] 9 Temas (padrão claro/escuro/sistema) · [x] 10 Configurações de marca
- [x] 11 Resolução do revendedor pelo domínio (só domínio verificado de revendedor ativo)
- [x] 12 Resolução do tenant autenticado (+ bloqueio de conta de outro domínio e de empresa/revendedor suspenso)
- [x] 13 Permissões administrativas (branches.view/manage; escopo por nível)
- [x] 14 Limites por empresa (usuários, filiais) · [x] 15 Limites por revendedor (empresas)
- [x] 16 Auditoria (alterações de revendedor/empresa/filial/domínio/marca registradas)
- [x] TenantContext + middleware ResolveTenancy (contexto único de empresa e revendedor)
- [x] Isolamento: escopos Eloquent + PostgreSQL RLS (resellers, tenants, branches, domains, brands, audit_logs)
- [x] RLS em execução: API, fila e agendador conectam como `erp_app` (sem superusuário) desde 28/11/2026
- [x] Testes: empresa não acessa outra (404) · RLS em SQL direto (com teste de mutação) · domínio · autorização · limites · campos protegidos
- [x] Painel do proprietário (Revendedores: criar, limites, suspender; marca e domínios de qualquer revendedor; verificar domínio)
- [x] Painel dos revendedores (Empresas: criar, suspender, limites · Filiais · Marca)
- [x] Interface de personalização White Label (cores com prévia e contraste AA, tema padrão, logotipo/favicon, domínios)
- [x] Painel da empresa (Minha empresa: só dados cadastrais · Filiais)
- [x] Front-end aplica a marca do domínio (GET /api/v1/brand): cores, título, favicon, logotipo e tema padrão; sem revendedor, marca padrão
- [x] Regra: personalização visual NÃO altera regras de segurança
- [~] Critério: dois revendedores, marcas e domínios diferentes, empresas totalmente isoladas — coberto por testes de API e de telas (77 front); falta conferir no navegador com usuários reais
- Fora do RLS (isolados na aplicação): users, roles/permissions, tokens — ver ADR 0005

## FASE 4 — White Label e revendedores (aprofundamento) [~] PRONTA EM CÓDIGO · falta conferir no navegador
Escopo definido com o usuário em 28/11/2026 (o texto original do Prompt Mestre não está disponível).
- [x] Usuários: convidar (e-mail com link para criar a senha, 7 dias), editar, suspender (encerra acessos), reenviar convite; limite de usuários da empresa
- [x] Papéis: de sistema (somente leitura) e personalizados por empresa/revendedor; nunca concede permissão que o usuário atual não tem; papel só no nível certo; sem alterar a si mesmo
- [x] Verificação de domínio por registro DNS TXT (`_erp-verify.<domínio>`), na hora e de hora em hora (`erp:domains:verify`); verificação manual pela plataforma mantida
- [x] E-mails com a marca do revendedor (remetente, responder-para, logotipo, cor) e links no domínio verificado: convite, redefinição de senha, confirmação de e-mail
- [x] Painel do revendedor: empresas (ativas/suspensas/limite), usuários (convites pendentes), filiais, empresas a ≥80% do limite, acessos recentes; plataforma vê o total
- [x] Suspensão/reativação de empresas em lote (com confirmação e auditoria)
- [x] Testes: 41 back-end e 16 front-end novos (160 e 93 no total)

## FASE 5 — Assinaturas e planos [~] PRONTA EM CÓDIGO · falta conferir no navegador
Decisão: docs/decisions/0006-cobranca.md (escopo definido com o usuário em 28/11/2026)
- [x] Dois níveis: plataforma → revendedor e revendedor → empresa
- [x] Planos com preço por ciclo (mensal/trimestral/anual), teste grátis, limites e módulos
- [x] Assinaturas: assinar, trocar plano/ciclo, cancelar; limites e módulos aplicados ao cliente
- [x] Faturas com numeração sequencial; baixa manual e anulação com motivo (gateway na Fase 10)
- [x] Rotina diária: fim do teste, novos períodos, atraso (aviso) e suspensão após carência; reativação ao pagar só do que a cobrança suspendeu
- [x] Módulos contratáveis: catálogo, middleware `module:<código>` e `modules` em /me
- [x] RLS nas 4 tabelas (revendedor não altera a própria assinatura/faturas) com teste de mutação
- [x] Telas: Planos, Assinaturas, Faturas (vendedor) e Minha assinatura (cliente)
- [x] Testes: 28 back-end e 18 front-end novos (188 e 111 no total)
- [ ] E-mail de fatura/atraso (hoje só na área de notificações)

## FASE 6 — ERP central (cadastros-base) [~] PRONTA EM CÓDIGO · falta conferir no navegador
Decisão: docs/decisions/0007-cadastros-base.md (escopo definido com o usuário em 28/11/2026)
- [x] Pessoas: cadastro único (física/jurídica) com papéis cliente/fornecedor/transportadora; CPF/CNPJ validados e únicos na empresa
- [x] Produtos e serviços: código único, unidade, categoria (2 níveis), GTIN validado, NCM/CEST/origem, custo e preço base
- [x] Tabelas de apoio: unidades, categorias, formas e condições de pagamento (cadastro padrão em toda empresa nova)
- [x] Tabelas de preço com vigência e uma padrão; preço vigente por item (tabela → preço base)
- [x] Consulta de CNPJ e CEP na BrasilAPI (cache; fora do ar não bloqueia)
- [x] Importação CSV de pessoas e produtos: modelo, prévia por linha/coluna, tudo ou nada, CSV do Excel
- [x] Cadastros por empresa (valem em todas as filiais); só usuários de empresa; RLS nas 8 tabelas
- [x] Telas: Pessoas, Produtos e serviços, Tabelas de preço, Tabelas de apoio, importação
- [x] Testes: 41 back-end e 16 front-end novos (229 e 127 no total)
- [ ] Preço e estoque por filial (→ Fase 7)

## FASE 7 — Estoque, compras e vendas [~] PRONTA EM CÓDIGO · falta conferir no navegador
Decisão: docs/decisions/0008-estoque-vendas-compras.md (escopo definido com o usuário em 28/11/2026)
- [x] Estoque por filial: saldo físico/reservado/disponível + movimentos imutáveis com saldo resultante
- [x] Ajuste manual, inventário por contagem (só a diferença) e transferência entre filiais
- [x] Estoque negativo configurável por empresa (padrão: bloqueado); trava de linha contra venda simultânea
- [x] Orçamento → pedido; pedido: confirmar reserva, faturar baixa, cancelar libera
- [x] Pedido de compra: enviar, receber (entrada + custo médio ponderado), cancelar
- [x] Devoluções de venda e de compra limitadas ao faturado/recebido
- [x] Numeração sequencial por empresa e tipo; módulo "estoque" do plano exigido; RLS nas 9 tabelas
- [x] Telas: Estoque, Orçamentos, Pedidos de venda (editor), Compras (editor), devoluções
- [x] Testes: 31 back-end e 11 front-end novos (260 e 138 no total)
- [ ] Teste de concorrência real (duas conexões) — a trava existe (FOR UPDATE), mas o teste automatizado roda numa só conexão
- [ ] Recebimento parcial; lote e validade (se for preciso para Food/Pet/Clínicas)
- [ ] Contas a receber/pagar a partir de vendas/compras (→ Fase 8) · nota fiscal (→ Fase 9)

## FASE 8 — Financeiro [~] PRONTA EM CÓDIGO · falta conferir no navegador
Decisão: docs/decisions/0009-financeiro.md (escopo definido com o usuário em 28/11/2026)
- [x] Contas a receber/pagar geradas por vendas faturadas e compras recebidas (parcelas pela condição de pagamento) e avulsas
- [x] Devoluções abatem títulos em aberto ou geram crédito (devolver ao cliente / crédito com fornecedor)
- [x] Baixa total/parcial com juros pró-rata, multa e desconto (percentuais por empresa); estorno por lançamento inverso
- [x] Contas (banco, caixa, carteira) com saldo pelos lançamentos imutáveis; transferências; lançamentos avulsos
- [x] Caixa por conta com abertura/fechamento e lançamento de sobra/quebra
- [x] Plano de contas (receitas/despesas, 2 níveis) com categorias de sistema
- [x] Fluxo de caixa realizado + previsto com saldo projetado
- [x] Conciliação OFX: importação sem duplicar, pareamento automático/manual, ignorar, lançar pela linha
- [x] Módulo "financeiro" do plano exigido; permissões finance.* e cash.operate; RLS nas 8 tabelas
- [x] Telas: Contas a receber/pagar, Contas e caixa, Fluxo de caixa, Conciliação, Plano de contas
- [x] Testes: 34 back-end e 13 front-end novos (294 e 151 no total)
- [ ] Boleto/Pix/cartão integrados (→ Fase 10) · DRE e centros de custo

## FASE 9 — Motor fiscal [~] EM ANDAMENTO · 9.1 a 9.3, 9.4A, 9.5 e 9.6 prontas em código · UFs iniciais: GO e DF
Plano: docs/fiscal/PLANO-MOTOR-FISCAL.md · Decisões: 0010 (9.1 fundação), 0011 (9.2 motor de regras) 0012 (9.3 cálculo) 0013 (9.4 documentos), 0020 (9.4B SEFAZ), 0021 (9.4C ISS/NFS-e), 0015 (9.5 entradas) 0016 (9.6A Simples/MEI) 0017 (9.6B Presumido/ICMS) e 0018 (9.6C Lucro Real) em docs/decisions
- [x] 9.1 Tabelas oficiais com vigência e fonte: NCM (Siscomex), municípios (IBGE), CFOP, CST/CSOSN, ICMS interestadual 4/7/12%, interna GO 19% e DF 20% (a validar)
- [x] 9.1 Comando erp:fiscal:reference (semeadura + importações com registro de versão)
- [x] 9.1 Regime tributário com histórico (MEI, Simples, Presumido, Real) e CRT/PIS-COFINS/IRPJ derivados; tela "Regime tributário"
- [x] 9.1 Campos fiscais: filial (CNPJ raiz, IE, IM, UF, município IBGE), produto (NCM validado, EX TIPI, tipo SPED, cClassTrib), pessoa (indIEDest, consumidor final, Simples, Suframa)
- [x] 9.1 IE de GO e DF com dígito verificador (aviso, não bloqueia)
- [x] 9.1 Testes: 42 back-end e 6 front-end novos (336 e 157 no total)
- [ ] 9.1 Importar CEST e cClassTrib (CBS/IBS) dos arquivos oficiais · contador validar alíquotas internas GO/DF
- [x] 9.2 Naturezas de operação (vendas, devoluções, transferências, remessas) com mapa de CFOP
- [x] 9.2 Regras por tributo (CFOP, ICMS, ICMS-ST, IPI, PIS/COFINS, CBS/IBS) da plataforma + exceções da empresa, com vigência, especificidade e empate = erro
- [x] 9.2 ICMS-ST com MVA ajustada, DIFAL, CST/CSOSN por regime; CBS 0,9% / IBS 0,1% (2026)
- [x] 9.2 Regras-base GO/DF semeadas (a conferir) · telas "Regras fiscais" e "Simulador fiscal"
- [x] 9.2 Testes: 21 back-end e 5 front-end novos
- [ ] 9.2 Contador conferir as regras-base · cadastrar MVA/benefícios por produto
- [x] 9.3 Cálculo por item (IPI, ICMS com redução/diferimento/FCP, ST com MVA ou pauta, DIFAL base única/dupla, PIS/COFINS com Tema 69, CBS/IBS, crédito do Simples) com memória de cálculo
- [x] 9.3 Pedidos de venda e orçamentos: rateio do desconto, total com ST/FCP-ST/IPI, bloqueio de confirmação/faturamento com erro fiscal, congelamento no faturamento, títulos e devoluções com o total cobrado
- [x] 9.3 Parâmetros (Tema 69, crédito do Simples por mês), painel de tributos no pedido e valores no simulador
- [x] 9.3 Testes: 20 back-end e 6 front-end novos
- [ ] 9.3 Contador conferir a base de CBS/IBS de 2026 e o método do DIFAL por UF · compras (tributos do XML) na 9.5
- [x] 9.4A Emissor por filial (A1 criptografado, séries, CSC), certificado de teste, numeração atômica
- [x] 9.4A NF-e e NFC-e: XML 4.00 (PL_010, com CBS/IBS) do pedido faturado, assinatura, validação no XSD, QR Code, DANFE/DANFCE
- [x] 9.4A Telas "Notas fiscais" e "Emissor de notas"; emitir pelo pedido faturado · permissão fiscal.issue
- [x] 9.4A Testes: 6 back-end (XSD real) e 4 front-end novos · suíte do back-end no contêiner com trava de banco de teste
- [x] 9.4B Envio à SEFAZ: NFC-e síncrona no caixa, NF-e pela fila (recibo), novas tentativas agendadas (erp:fiscal:transmit), duplicidade e rejeição tratadas
- [x] 9.4B Contingência: NFC-e off-line automática (mesmo número) ou manual, SVC-AN/SVC-RS pela UF, EPEC; envio automático quando a SEFAZ volta
- [x] 9.4B Eventos: cancelamento no prazo, carta de correção (1–20), inutilização (números de notas rejeitadas viram pendência), status do serviço
- [x] 9.4B Telas: ações na lista de notas, números a inutilizar, SEFAZ e contingência no emissor, avisos no PDV · SEFAZ simulada em todos os testes
- [x] 9.4B Testes: 9 back-end e 3 front-end novos (e os de emissão/PDV adaptados)
- [ ] 9.4B Testar em homologação real (A1 + credenciamento + CSC) · prazos de cancelamento por UF · aviso de off-line perto de 24 h · desfazer venda ao cancelar
- [x] 9.4C Serviço no cadastro (item LC 116, cTribNac, NBS, retenções) e regras de ISS por município/item (Goiânia e Brasília semeados a conferir)
- [x] 9.4C Cálculo: ISS (local de incidência, Simples no DAS, retenção pelo tomador), retenções PIS/COFINS/CSLL, IRRF e INSS com dispensa até R$ 10; título a receber líquido
- [x] 9.4C NFS-e Padrão Nacional: DPS assinada por código de serviço, envio à API nacional, rejeição, reenvio agendado, cancelamento e DANFSe; NF-e só com as mercadorias
- [x] 9.4C Apuração do ISS por filial e município (Presumido/Real) · telas: serviço no produto, regra de ISS, NFS-e no pedido, série da DPS
- [x] 9.4C Testes: 9 back-end e 3 front-end novos
- [ ] 9.4C Validar DPS/evento no XSD e na produção restrita (A1) · alíquotas por item GO/DF · provedores municipais · Bloco A do SPED · retenções como crédito · ISS como tomador
- [ ] Certificado A1 real + credenciamento na SEFAZ GO/DF + CSC (do lado do negócio) · instalar php8.4-soap no host
- [x] 9.5 Importação do XML (.xml ou .zip) com proteção contra XXE; fornecedor criado pela nota; recusa duplicada e de outra empresa
- [x] 9.5 Vínculo item → produto (memória por fornecedor, GTIN) com fator de conversão; conferência com o pedido de compra
- [x] 9.5 Créditos por regime e uso do item (ICMS, IPI, PIS/COFINS sem ICMS na base, CIAP, CBS/IBS) e custo líquido no estoque
- [x] 9.5 Entrada: compra recebida, estoque, contas a pagar pelas duplicatas · telas "Notas de entrada" e conferência
- [x] 9.5 Testes: 12 back-end e 3 front-end novos
- [ ] 9.5 Distribuição DF-e e manifestação do destinatário (precisa do A1) · contador conferir a base de crédito de PIS/COFINS
- [x] 9.6A Simples Nacional: receita do mês por anexo, RBT12 (com início de atividade), alíquota efetiva, fator "r", segregação de ST, avisos de sublimite/teto
- [x] 9.6A MEI: DAS fixo pelo salário mínimo (parâmetro com vigência) e acompanhamento do limite anual
- [x] 9.6A Fechar (guia no contas a pagar, mês travado) e reabrir (motivo, auditoria); tela "Apurações" e parâmetros da plataforma
- [x] 9.6A Testes: 12 back-end e 4 front-end novos
- [ ] 9.6A Contador conferir tabelas dos Anexos e partilha · monofásico no Simples · feriados no vencimento · salário mínimo de 2026
- [x] 9.6B ICMS por filial: débitos × créditos (entradas e devoluções), saldo credor transportado, FCP, ST e DIFAL por UF de destino
- [x] 9.6B Presumido: PIS/COFINS cumulativo mensal (DARF 8109/2172) e IRPJ/CSLL trimestral com presunção ajustável, outras receitas e adicional (DARF 2089/2372)
- [x] 9.6B Uma guia por código no contas a pagar; IRPJ/CSLL fechado trava o trimestre; tela com um cartão por apuração
- [x] 9.6B Testes: 5 back-end novos (e 9.6A adaptados) e 2 front-end novos
- [ ] 9.6B Contador conferir prazos do ICMS em GO/DF e presunções · regime de caixa · quotas do IRPJ/CSLL
- [x] 9.6C CIAP no ICMS (1/48 × coeficiente de saídas tributadas) e IPI por filial com saldo credor
- [x] 9.6C PIS/COFINS não cumulativo: débitos, créditos das entradas e devoluções, rateio, saldo credor (DARF 6912/5856)
- [x] 9.6C LALUR/LACS (lucro, adições, exclusões, parte B) com compensação de 30%; IRPJ/CSLL trimestral (DARF 0220/6012)
- [x] 9.6C Estimativa mensal por receita (DARF 2362/2484) e por balancete de suspensão/redução; prévia do ajuste anual
- [x] 9.6C Testes: 7 back-end e 1 front-end novos
- [ ] 9.6C Contador conferir códigos/prazos e o rateio de créditos · contabilidade completa · parte B de diferenças temporárias
- [x] 9.7 EFD ICMS/IPI por estabelecimento: blocos 0, B, C (C100/C101/C170 entradas/C190), D, E (E110/E111/E116, ST E200-E250, DIFAL E300-E316, IPI E500-E520), G, H (inventário opcional), K, 1 e 9
- [x] 9.7 EFD-Contribuições pela empresa: 0110 conforme regime, 0140 por estabelecimento, C010/C100/C170/C175, M100-M810 (créditos, contribuição, DARF, receitas não tributadas)
- [x] 9.7 Checagens internas (campos obrigatórios, totais, comparação com a apuração, notas sem retorno), histórico com hash, download em ISO-8859-1
- [x] 9.7 Configurações: contador (0100), códigos por UF, conta do estoque, perfil e atividade da EFD por estabelecimento; tela SPED
- [x] 9.7 Testes: 7 back-end e 3 front-end novos
- [ ] 9.7 Validar no PVA com dados reais · contador conferir códigos por UF (GO/DF), COD_VER e FCP · blocos G e K · registros 1100 e M215/M220 · retificadora · ECD/ECF

## PDV (antecipado a pedido do usuário) [~] PRIMEIRA VERSÃO ONLINE PRONTA EM CÓDIGO
Decisão: docs/decisions/0014-pdv-frente-de-caixa.md
- [x] Tela /pdv responsiva (celular, tablet, computador): leitor USB/Bluetooth, câmera, busca, atalhos, balança
- [x] Venda com várias formas de pagamento e troco; caixa aberto; dinheiro no caixa e Pix/cartão a receber
- [x] NFC-e por padrão (NF-e para cliente com CNPJ); venda não se perde se a nota falhar
- [x] Testes: 10 back-end e 8 front-end novos
- [x] Offline com sincronização (Fase 18 — SEUPDV) · [x] Pix automático e maquininha Point (Fase 10B) · [x] impressora térmica (cupom 58/80 mm, Fase 16) · [x] PWA instalável (Fase 16) · [ ] TEF de outros adquirentes

## FASE 10 — HUB de pagamentos [~] PRONTA EM CÓDIGO (10A e 10B) · falta testar com conta real · provedor: Mercado Pago
Decisão: docs/decisions/0022-hub-de-pagamentos.md
- [x] 10A Conta de recebimento por empresa/revendedor/plataforma (credenciais criptografadas, teste de conexão, conta financeira)
- [x] 10A Cobranças Pix, boleto e link de cartão para títulos a receber e faturas da plataforma; uma pendente por vez; cancelar
- [x] 10A Webhook assinado (guarda → fila → confere → consulta o provedor) + consulta de segurança (erp:payments:sync)
- [x] 10A Baixa automática no título (conta financeira) e na fatura (reativa assinatura); nunca em dobro; estorno sinalizado
- [x] 10A Telas: Pagamentos, botão Cobrar (receber e faturas), Pagar em Minha assinatura · RLS testado
- [x] 10A Testes: 10 back-end e 4 front-end novos
- [ ] 10A Testar com credenciais de teste do Mercado Pago e webhook (precisa de https) · tarifa como despesa · multa/juros no boleto
- [x] 10B Pix com QR no PDV (consulta a cada 3 s, trava a linha paga, cancelar) e cartão na maquininha Point (crédito 1–12x/débito)
- [x] 10B Venda usa a cobrança paga (conferida e travada): título baixado na conta do Mercado Pago · maquininhas por filial na tela Pagamentos
- [x] 10B Testes: 3 back-end e 4 front-end novos
- [ ] 10B Testar com maquininha real (modo PDV) · webhook do Point · estorno no PDV · TEF de outras adquirentes
- [ ] Outros provedores · split/subcontas

## FASE 11 — Food (restaurantes) [x] PRONTA EM CÓDIGO (11A e 11B)
Decisão: docs/decisions/0023-food-restaurantes.md
- [x] 11A Cardápio com estação de produção e grupos de opções/adicionais (mín./máx., acréscimo)
- [x] 11A Mesas por filial (lote), comandas por mesa ou avulsas, transferir, cancelar item (motivo se já enviado) e comanda
- [x] 11A Produção (KDS) por estação: fila por antiguidade, opções e observação, avanço por toque, destaque de atraso
- [x] 11A Conta com taxa de serviço opcional e divisão; fechamento como venda do PDV (estoque, financeiro, NFC-e, Pix/maquininha), taxa fora da nota
- [x] 11A Testes: 9 back-end (inclui RLS) e 3 front-end novos
- [x] 11B Delivery e retirada (cliente, endereço, taxa de entrega padrão e por pedido, fora da nota) e balcão
- [x] 11B Quadro de pedidos: recebido → em preparo → saiu/pronto → entregue, com entregador; pago ou a receber
- [x] 11B Reservas: agenda do dia, mesa opcional sem conflito (2 h), acomodar abre a comanda, cancelar, não compareceu
- [x] 11B Testes: 3 back-end + RLS de reservas e 2 front-end novos
- [ ] Depois: iFood e marketplaces (credenciais do parceiro) · app do garçom dedicado · impressão na cozinha (agente local)

## FASE 12 — Agenda [x] PRONTA EM CÓDIGO (12A e 12B)
Decisão: docs/decisions/0024-agenda.md
- [x] 12A Profissionais por filial, expediente semanal com pausa (fuso da empresa), folgas e bloqueios
- [x] 12A Serviços com duração; serviços por profissional com duração e preço próprios
- [x] 12A Horários livres por intervalo; agendar/remarcar sem conflito (trava por profissional), encaixe fora do expediente
- [x] 12A Situação: agendado → confirmado → chegou → em atendimento; cancelar (motivo) e não compareceu liberam o horário
- [x] 12A Cobrança no caixa: um ou mais serviços do cliente viram venda do PDV; NFS-e opcional
- [x] 12A Telas Agenda (colunas por profissional) e Configurar agenda; permissões agenda.book / agenda.manage
- [x] 12A Testes: 9 back-end (inclui RLS) e 3 front-end
- [x] 12B Agendamento online sem login pelo link da filial (só a empresa do link fica visível; RLS); profissional ou "qualquer um"
- [x] 12B Regras: antecedência mínima, dias à frente, prazo de cancelamento; consulta e cancelamento pelo código
- [x] 12B E-mails ao cliente (confirmação, lembrete, cancelamento) com o nome da empresa; lembrete agendado (erp:agenda:remind)
- [x] 12B Confirmar pelo WhatsApp (link pronto); limites por IP nas rotas públicas
- [x] 12B Testes: 5 back-end e 3 front-end novos
- [ ] Depois: WhatsApp automático (API, credenciais) · sinal/pagamento antecipado online · pacotes e comissão

## FASE 13 — Clínicas [x] PRONTA EM CÓDIGO (13A e 13B)
Decisão: docs/decisions/0025-clinicas.md
- [x] 13A Pacientes: ficha ligada ao cadastro, dados de saúde criptografados; recepção (clinic.patients) não vê saúde
- [x] 13A Prontuário imutável (API + trigger no banco), adendos, assinatura congelada com conselho; acesso auditado
- [x] 13A Receita, atestado e pedido de exames para impressão; "Abrir prontuário" a partir da Agenda
- [x] 13A Papel "Profissional de saúde"; conselho/especialidade e usuário do profissional
- [x] 13A Testes: 6 back-end (inclui RLS e imutabilidade) e 4 front-end
- [x] 13B Operadoras (ANS, prazo), planos, tabela de procedimentos (valor, coparticipação, TUSS) e carteirinhas
- [x] 13B Agendar por convênio (carteirinha válida, do paciente, com preço); coparticipação no caixa ou "Concluir pelo convênio"
- [x] 13B Guias, lote por operadora com título a receber, planilha do lote e retorno com glosa (ajusta o título)
- [x] 13B Permissão clinic.billing; tela Convênios (operadoras e faturamento); testes 4 back-end e 3 front-end novos
- [ ] Depois: TISS XML/webservice da ANS · assinatura ICP-Brasil · odontograma

## FASE 14 — Pet [x] PRONTA EM CÓDIGO
Decisão: docs/decisions/0026-pet.md
- [x] Pets ligados ao tutor (cadastro), ficha completa, falecimento sem perder o histórico
- [x] Prontuário veterinário (só inclusão, CRMV): clínico só para pet.records; equipe registra banho/tosa e anotações
- [x] Carteira de vacinação com lote e próxima dose; vacinas a vencer com WhatsApp; lembrete por e-mail (erp:pet:vaccine-remind)
- [x] Agenda com o pet (cliente = tutor) e a situação "pronto para buscar" com aviso ao tutor
- [x] Testes: 6 back-end (inclui RLS) e 3 front-end novos
- [ ] Depois: fotos · pacotes de banho · hotel/creche · leva e traz

## FASE 15 — Agro [x] PRONTA EM CÓDIGO (lavoura)
Decisão: docs/decisions/0027-agro.md
- [x] Fazendas (filial do estoque, CAR, inscrição de produtor) e talhões
- [x] Safras com produto colhido e meta; plantio por talhão (área ≤ talhão, cultivar)
- [x] Caderno de campo: insumos baixam do estoque, custo de serviços, carência na pulverização, estorno com motivo
- [x] Colheita entra no estoque (custo da safra); colher na carência só com justificativa (auditoria)
- [x] Resultado: custo/ha, produtividade × meta, custo por unidade colhida, por talhão
- [x] Testes: 9 back-end (inclui RLS) e 2 front-end
- [ ] Depois: NF-e de produtor (A1) · pecuária · máquinas e mapas · contratos e receita por safra

## FASE 16 — SEUPOS [x] PRONTA EM CÓDIGO (PWA)
Decisão: docs/decisions/0028-apps-pwa-seupos.md
- [x] Apps como PWA (sem dependências novas): manifesto por app (frontend/public/apps/*), "Instalar app", service worker com o app inteiro guardado (testado off-line no Chrome)
- [x] SEUPOS = PDV instalável; cupom térmico 58/80 mm (sem valor fiscal ou com o número da NFC-e)
- [x] Testes: cupom (escape, larguras, totais) e impressão no PDV; bootstrap com a empresa
- [ ] Depois: empacotamento nativo e impressora/TEF da maquininha (SDKs; exigem aprovação de dependências) · NFC-e real (A1)

## FASE 17 — SEUPOS Food (app do garçom) [x] PRONTA EM CÓDIGO (PWA)
Decisão: docs/decisions/0028-apps-pwa-seupos.md
- [x] /garcom instalável: mesas com total e itens prontos (atualiza a cada 10 s), comandas de balcão
- [x] Comanda no celular: cardápio com opções, enviar à cozinha, "Entregue" nos prontos, conta por pessoa
- [x] Fechamento/pagamento seguem no caixa; teste de tela do fluxo completo
- [ ] Depois: impressão na cozinha (agente local) · chamada do garçom pelo cliente (QR na mesa)

## FASE 18 — SEUPDV off-line [x] PRONTA EM CÓDIGO (PWA)
Decisão: docs/decisions/0028-apps-pwa-seupos.md
- [x] /caixa instalável: bootstrap e catálogo inteiro guardados no aparelho (IndexedDB), busca local
- [x] Venda sem internet vai para a fila com client_ref; sincronização automática e idempotente (POST /pos/sync); recusadas para conferir
- [x] Sessão sem rede com o último usuário do aparelho (só por falta de rede)
- [x] Testes: back-end (catálogo, sincronização, reenvio, recusas) e front-end (fila, busca, tela, sessão); fluxo completo off-line no Chrome
- [ ] Depois: NFC-e em contingência off-line no SEUPDV (A1) · impressora/TEF nativos

## FASE 19 — Homologação geral [~] FEITA A PARTE SEM DEPENDÊNCIA EXTERNA
Decisão: docs/decisions/0030-homologacao-e-implantacao.md · Relatório: docs/homologacao/RELATORIO-2026-11-29.md
- [x] Ambiente de demonstração com todos os módulos e um usuário por papel (erp:demo:seed)
- [x] Varredura de todas as telas por papel em navegador real (scripts/homologacao-telas.cjs): 5 × 54 telas sem problema na imagem de produção
- [x] Teste de carga (scripts/carga.cjs): zero erros; números da máquina local no relatório
- [x] Suítes completas + segurança, financeiro e off-line; 2 defeitos encontrados e corrigidos (permissão de /payments, reembolso com desconto)
- [ ] Homologação fiscal na SEFAZ (A1) · pagamentos e e-mails reais (credenciais) · carga no servidor definitivo · roteiros com usuários reais

## FASE 20 — Implantação e produção [~] PRONTA PARA RECEBER O SERVIDOR
- [x] Imagem de produção nginx + php-fpm (web, fila, agendador, migrate) e docker-compose.production.yml — construída e testada localmente
- [x] CI no GitHub (back-end com PostgreSQL 17, Pint, front-end com build); projeto inteiro formatado
- [x] Guia de implantação (nginx, systemd/cron, variáveis, atualização, backup, monitoramento) e .env.production.example
- [ ] Servidor, domínio e TLS · domínios dos revendedores · cópia do backup fora do servidor · monitoramento externo · go-live

## MARKETING E RASTREAMENTO [x] PRONTO (pedido de 30/11/2026)
Decisão: docs/decisions/0031-marketing-e-rastreamento.md
- [x] Google Analytics 4, Tag Manager, Google Ads (conversão), Meta Pixel, TikTok, Microsoft Clarity e UET, LinkedIn, Pinterest — por nível (plataforma, revendedor, empresa), só IDs validados
- [x] Só nas páginas públicas (login, senha, convite, agendamento online); login recarrega a página para nada seguir no sistema
- [x] Banner de cookies (LGPD) com categorias e Consent Mode v2; nada carrega antes do aceite
- [x] Agendamento online = conversão (valor em R$) em todas as ferramentas
- [x] Search Console, Bing, Meta e Pinterest: meta tags no HTML inicial, arquivos de verificação, robots.txt e sitemap.xml por domínio
- [x] Tela "Marketing e rastreamento"; testes back (validação, níveis, RLS, rotas públicas) e front (consentimento, eventos)
- [ ] Depois: envio pelo servidor (Conversions API/Events API, com tokens) · landing pages

## TRANSVERSAIS (Prompt Mestre) — acompanhados até o fim
- Segurança: [x] hash de senha · [x] MFA · [x] CSRF · [x] rate limiting · [x] validação · [~] criptografia (dados sensíveis cifrados; TLS quando houver servidor — Fase 20) · [x] backup (erp:backup diário, criptografado, retenção; restauração testada — ADR 0029) · [x] retenção/LGPD (relatório do titular, anonimização inclusive na auditoria, erp:retention:purge) · [x] gestão de segredos (erp:secrets:check, rotação com erp:secrets:reencrypt) · [x] proteção de arquivos (logotipos: tipo/tamanho/dimensão, sem SVG)
- Testes: [x] unitários/integração/API/autorização · [x] multi-tenant (3A: aplicação + RLS) · [x] financeiros (FinancialIntegrityTest: parcelas, caixa, baixas, desconto e devolução) · [~] fiscais (9.1) · [x] offline (SEUPDV: unidade, tela e navegador real) · [x] carga (scripts/carga.cjs; repetir no servidor definitivo) · [x] segurança (SecurityPolicyTest: rotas sem login só as públicas, toda rota com permissão, sem IDOR entre empresas) · [~] interface
- Documentação: [x] /docs (guias, módulos, decisões, banco, API) · [x] guia de instalação · [x] guia de desenvolvimento · [x] guia de implantação · [x] manual administrativo · [x] manual de revendedores · [x] dicionário de dados (erp:docs:data-dictionary) · [x] OpenAPI (erp:openapi, 260 caminhos)
- Estrutura: [x] /backend→raiz Laravel (decisão registrada) · [ ] /mobile · [~] /apps/* (fases 16–18 como PWA no frontend; /apps reservado ao empacotamento nativo — ADR 0028)
