# 0024 — Agenda (Fase 12)

Data: 29/11/2026 · Situação: aceita (12A e 12B)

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

## 12B — Agendamento online e lembretes

- **Link público por filial** (`branches.agenda_booking_slug`, único entre todas as empresas): `/agendar/<endereço>`.
  - Ligado/desligado em Configurar agenda; endereço escolhido ou gerado (nome da empresa + filial + 4 caracteres).
  - Sem login: a função `erp_resolve_booking(slug)` (SECURITY DEFINER, devolve só ids, como `erp_resolve_domain`)
    identifica empresa e filial; a requisição entra no contexto **só daquela empresa**
    (`TenantContext::enterPublicTenant`), com escopos e RLS valendo como para um usuário dela.
  - Só abre se a empresa está ativa e tem o módulo `agenda`.
- **O que o cliente vê**: serviços feitos pelos profissionais que atendem online (`agenda_professionals.online`),
  profissional ou "qualquer um" (fica com o primeiro livre naquele horário), dia e horários livres.
- **Regras por empresa** (`tenants.agenda_booking`): antecedência mínima (padrão 60 min), até quantos dias à frente (30)
  e até quando o cliente cancela pelo link (120 min antes).
- **Reserva**: nome, celular com DDD (obrigatórios), e-mail e observação.
  - Usa o mesmo `AgendaService::save`: sem conflito e dentro do expediente.
  - Origem `online`; gera um código público de 32 caracteres.
- **Consulta e cancelamento** pelo código (`/agendar/<endereço>/reserva/<código>`).
  - A função `erp_resolve_booking_token` resolve a empresa.
  - O cancelamento fica registrado com o motivo "Cancelado pelo cliente (link)".
- **E-mails ao cliente** (fila): confirmação, lembrete e cancelamento.
  - Nome da empresa como remetente, cores do revendedor (`BrandMail::applyForTenant`) e botão para ver ou cancelar.
- **Lembrete**: `erp:agenda:remind` a cada 5 min envia uma vez (`reminder_sent_at`, marcado antes de enfileirar)
  para agendamentos que começam dentro de `tenants.agenda_reminder_hours` (padrão 24 h; 0 desliga).
  - Destino: e-mail informado ou o do cadastro do cliente.
- **WhatsApp**: botão "Confirmar pelo WhatsApp" no atendimento.
  - Abre `wa.me` com a mensagem pronta; o envio é feito pelo próprio WhatsApp do estabelecimento.
  - Envio automático por API (WhatsApp Business) fica para depois: precisa de conta e credenciais do usuário.
- **Proteção**:
  - limites por IP nas rotas públicas (60 consultas e 15 gravações por minuto);
  - telefone validado;
  - código de 32 caracteres.

## Fica para depois

- WhatsApp automático (API oficial, com credenciais).
- Pagamento antecipado/sinal no agendamento online (pode usar o HUB de pagamentos).
- Agenda recorrente (pacotes) e comissão de profissionais.
