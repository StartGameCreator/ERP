# 0024 — Agenda (Fase 12)

Data: 29/11/2026 · Situação: aceita (12A)

## Contexto

O módulo `agenda` (já no catálogo de módulos do plano) atende salões, barbearias, estética e serviços com hora marcada,
e serve de base para Clínicas (Fase 13) e Pet (Fase 14). O escopo foi decidido por mim, conforme a autonomia
combinada com o usuário (escolher a opção recomendada e registrar aqui).

## Decisões (12A)

- **Profissionais** por filial (`agenda_professionals`), com cor na agenda e opcionalmente ligados a um usuário.
  - Nascem com expediente de segunda a sábado, 9h às 18h, ajustável.
  - Inativo some da agenda.
- **Expediente semanal** (`agenda_working_hours`): vários intervalos por dia (pausa para almoço), sem sobreposição.
  - Horas e "dia" são no **fuso da empresa** (`tenants.timezone`); no banco, tudo em UTC.
- **Serviços**: são produtos do tipo `service`.
  - Duração padrão em `products.duration_minutes`; sem duração, 30 min.
  - Cada profissional escolhe os serviços que faz (`agenda_professional_services`), com duração e preço próprios
    opcionais. Sem preço próprio, vale a tabela de preços.
- **Folgas e bloqueios** (`agenda_blocks`): período e motivo; ocupam o horário como um agendamento.
- **Horários livres**: de N em N minutos (`tenants.agenda_slot_minutes`, padrão 15). Só entram horários que cabem
  inteiros no expediente, não batem com agendamento ativo nem bloqueio e ainda não passaram.
- **Agendar e remarcar**:
  - Trava por profissional (advisory lock), para que dois atendentes não peguem o mesmo horário.
  - Conflito nunca é aceito. Fora do expediente, só como **encaixe** (marcado de propósito).
  - Cliente do cadastro (`people`) ou só nome e telefone.
  - Só se remarca o que ainda não foi atendido.
- **Situação**: agendado → confirmado → chegou → em atendimento.
  - Cancelar exige motivo e fica na auditoria; libera o horário.
  - "Não compareceu" também libera o horário e fica registrado.
- **Atendimento concluído = cobrança no caixa**:
  - Um ou mais agendamentos do mesmo cliente (mesma filial) viram uma venda do PDV (`PosService::sell`, com o novo
    `customer_id`): títulos, caixa, Pix e maquininha, como no PDV e na Food.
  - Serviço não vai em NFC-e. A venda sai sem nota de mercadoria e, se pedido (e com o módulo fiscal), emite a
    **NFS-e** (`NfseIssuer`). Se a NFS-e falhar, a venda fica e o erro aparece (emitir depois pelo Fiscal).
- **Acesso**: módulo `agenda`.
  - Permissões novas: `agenda.book` (agendar e atender; funcionário, gerente e administrador) e `agenda.manage`
    (profissionais, expediente, serviços e bloqueios; gerente e administrador).
- **RLS** nas cinco tabelas novas, testado em SQL direto.

## Telas

- **Agenda**:
  - uma coluna por profissional, com expediente, bloqueios e agendamentos pelo horário;
  - toque no vazio agenda naquele horário;
  - diálogo com os horários livres do serviço, encaixe e busca de cliente;
  - no agendamento: confirmar, chegou, iniciar, remarcar, não compareceu, cancelar e cobrar (juntando os outros
    serviços do cliente no dia).
- **Configurar agenda**: profissionais (cor, ativo), expediente com pausa, serviços com duração e preço próprios,
  folgas e bloqueios, duração padrão dos serviços e intervalo dos horários.

## Próximo (12B)

Agendamento online pelo cliente (link público por empresa/filial) e lembretes (e-mail; link de WhatsApp).
