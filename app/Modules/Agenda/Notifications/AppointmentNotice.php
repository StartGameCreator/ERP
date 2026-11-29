<?php

namespace App\Modules\Agenda\Notifications;

use App\Modules\Agenda\Models\Appointment;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Services\BrandLinks;
use App\Modules\Tenants\Services\BrandMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** E-mail ao cliente sobre o agendamento: confirmação, lembrete ou cancelamento (com o link para consultar/cancelar). */
class AppointmentNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public const KINDS = ['booked', 'reminder', 'ready', 'canceled'];

    public function __construct(public string $appointmentId, public string $kind) {}

    /** @return array<int,string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $appointment = Appointment::withoutGlobalScopes()->with(['product', 'professional', 'pet'])->findOrFail($this->appointmentId);
        $tenant = Tenant::withoutGlobalScopes()->findOrFail($appointment->tenant_id);
        $branch = Branch::withoutGlobalScopes()->findOrFail($appointment->branch_id);
        $company = $tenant->trade_name ?: $tenant->legal_name;
        $when = $appointment->starts_at->copy()->setTimezone($tenant->timezone ?: 'America/Sao_Paulo');
        $date = $when->locale('pt_BR')->translatedFormat('l, d/m/Y \à\s H:i');
        $what = "{$appointment->product->name} com {$appointment->professional->name}";
        $message = (new MailMessage)->greeting("Olá, {$appointment->customer_name}!");
        $message = match ($this->kind) {
            'booked' => $message->subject("Agendamento confirmado — {$company}")->line("Seu horário está marcado: {$what}.")->line(ucfirst($date).'.'),
            'ready' => $message->subject(($appointment->pet?->name ?? 'Seu atendimento')." está pronto para buscar — {$company}")
                ->line(($appointment->pet ? "{$appointment->pet->name} já terminou: {$appointment->product->name}." : "Seu atendimento ({$appointment->product->name}) está pronto."))->line('Pode vir buscar quando quiser.'),
            'reminder' => $message->subject("Lembrete do seu horário — {$company}")->line("Lembrete: {$what}.")->line(ucfirst($date).'.'),
            default => $message->subject("Agendamento cancelado — {$company}")->line("O agendamento de {$what} ({$date}) foi cancelado."),
        };
        if (in_array($this->kind, ['booked', 'reminder'], true) && $appointment->public_token && $branch->agenda_booking_slug) {
            $url = app(BrandLinks::class)->frontendUrl($tenant->reseller_id)."/agendar/{$branch->agenda_booking_slug}/reserva/{$appointment->public_token}";
            $message->action('Ver ou cancelar o agendamento', $url);
        }
        if ($branch->name) {
            $message->line("Local: {$company} — {$branch->name}.");
        }

        return app(BrandMail::class)->applyForTenant($message, $tenant);
    }
}
