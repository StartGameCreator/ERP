# 0025 — Clínicas (Fase 13)

Data: 29/11/2026 · Situação: aceita (13A)

## Contexto

O módulo `clinicas` atende consultórios e clínicas (médicas, odontológicas, psicologia, fisioterapia, nutrição). Ele
usa a Agenda (Fase 12) para horários, atendimento e cobrança. O escopo foi decidido por mim, conforme a autonomia
combinada com o usuário. Dado de saúde é **dado pessoal sensível** (LGPD art. 11), e o prontuário tem regras dos
conselhos (guarda mínima de 20 anos, autoria e integridade; CFM 1.638/2002 e 1.821/2007).

## Decisões (13A)

- **Paciente** = pessoa do cadastro (`people`) + ficha clínica (`clinic_patients`).
  - Ficha: nascimento, sexo, nome social, tipo sanguíneo, alergias, condições, medicamentos, contato de emergência
    e observações.
  - CPF único no cadastro: avisa e sugere buscar o paciente existente.
- **Criptografia**: os campos de saúde da ficha e todo o conteúdo do prontuário são gravados criptografados
  (`encrypted` do Laravel, com a APP_KEY).
  - Consequência: não há busca por conteúdo clínico, e a APP_KEY precisa de backup e guarda (gestão de segredos,
    Fase 20).
- **Dois níveis de acesso**:
  - `clinic.patients` (recepção): ficha sem dados de saúde, agenda e "abrir prontuário".
  - `clinic.records` (profissional de saúde): dados de saúde e prontuário.
  - O servidor nem devolve os dados de saúde sem a permissão, e ignora tentativas de alterá-los.
  - Papel de sistema novo: **Profissional de saúde** (agenda, pacientes e prontuário; sem financeiro, estoque nem
    configurações).
- **Prontuário** (`clinic_records`): anamnese, evolução, receita, atestado (dias, CID opcional, com autorização do
  paciente), pedido de exames e **adendo**.
  - **Imutável**: não há alteração nem exclusão na API, e um *trigger* no banco recusa UPDATE/DELETE. A correção é um
    adendo ligado ao registro original (adendo de adendo não).
  - Expurgo legal (prazo vencido, ordem judicial) só com a sessão marcada de propósito
    (`SET app.allow_record_purge = 'on'`), fora da aplicação.
  - **Assinatura congelada** no registro: nome, conselho (CRM 12345/SP…) e especialidade do profissional ligado ao
    usuário que registra. Nunca usa o conselho de outro profissional.
  - Assinatura digital ICP-Brasil (receita digital válida em farmácia) fica para depois: depende do certificado do
    profissional.
- **Auditoria de acesso**:
  - cada abertura do prontuário, da ficha com dados de saúde e de impressão de documento gera `clinic_record.viewed`;
  - cada registro gera `clinic_record.created`.
- **Profissional** (Agenda) ganha conselho, número, UF e especialidade, e o usuário que assina por ele.
- **Agenda → prontuário**: "Abrir prontuário" no agendamento usa a pessoa vinculada. Se só houver nome e telefone,
  cria a pessoa e a vincula. O registro feito dali fica ligado ao agendamento.
- **Impressão**: receita, atestado e pedido de exames em página própria (A4), com cabeçalho da clínica, paciente
  (CPF), data por extenso, cidade e linha de assinatura.
- **RLS** nas duas tabelas novas, testado em SQL direto.

## Próximo (13B)

Convênios: operadoras, planos, preços por procedimento, carteirinha do paciente, atendimento por convênio e conta a
receber da operadora (lote/guia simplificada; TISS completo depois).
