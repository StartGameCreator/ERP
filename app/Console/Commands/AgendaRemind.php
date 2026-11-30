<?php

namespace App\Console\Commands;

use App\Modules\Agenda\Models\Appointment;
use App\Modules\Agenda\Notifications\AppointmentNotice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/** Lembrete por e-mail dos agendamentos que começam dentro da antecedência configurada pela empresa (uma vez cada). */
class AgendaRemind extends Command
{
    protected $signature = 'erp:agenda:remind';

    protected $description = 'Envia o lembrete por e-mail dos próximos agendamentos (Agenda)';

    public function handle(): int
    {
        $sent = 0;
        // Empresa com lembrete ligado (horas > 0); o horário do agendamento ainda não passou.
        Appointment::withoutGlobalScopes()->join('tenants', 'tenants.id', '=', 'agenda_appointments.tenant_id')
            ->leftJoin('people', 'people.id', '=', 'agenda_appointments.customer_id')
            ->whereIn('agenda_appointments.status', ['booked', 'confirmed'])->whereNull('agenda_appointments.reminder_sent_at')
            ->where('tenants.agenda_reminder_hours', '>', 0)->where('agenda_appointments.starts_at', '>', now())
            ->whereRaw('agenda_appointments.starts_at <= ?::timestamp + make_interval(hours => tenants.agenda_reminder_hours)', [now()->utc()->toDateTimeString()])
            ->whereRaw("coalesce(nullif(agenda_appointments.customer_email, ''), nullif(people.email, '')) is not null")
            ->select('agenda_appointments.id', DB::raw("coalesce(nullif(agenda_appointments.customer_email, ''), people.email) as email"))
            ->orderBy('agenda_appointments.starts_at')->limit(500)->get()
            ->each(function ($row) use (&$sent) {
                // Marca antes de enfileirar: uma execução sobreposta não manda duas vezes.
                $claimed = Appointment::withoutGlobalScopes()->whereKey($row->id)->whereNull('reminder_sent_at')->update(['reminder_sent_at' => now()]);
                if ($claimed === 1) {
                    Notification::route('mail', $row->email)->notify(new AppointmentNotice($row->id, 'reminder'));
                    $sent++;
                }
            });
        $this->info("Lembretes enviados: {$sent}.");

        return self::SUCCESS;
    }
}
