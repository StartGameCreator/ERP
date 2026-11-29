<?php

namespace App\Modules\Pet\Notifications;

use App\Modules\Pet\Models\Pet;
use App\Modules\Pet\Models\PetRecord;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Services\BrandMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Lembrete ao tutor: a próxima dose de vacina/vermífugo do pet está chegando. */
class VaccineReminder extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $recordId) {}

    /** @return array<int,string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $record = PetRecord::withoutGlobalScopes()->findOrFail($this->recordId);
        $pet = Pet::withoutGlobalScopes()->with('tutor')->findOrFail($record->pet_id);
        $tenant = Tenant::withoutGlobalScopes()->findOrFail($record->tenant_id);
        $company = $tenant->trade_name ?: $tenant->legal_name;
        $what = ($record->kind === 'vaccine' ? 'vacina ' : 'vermífugo ').($record->body['product'] ?? '');
        $message = (new MailMessage)->subject("Lembrete: {$what} de {$pet->name} — {$company}")->greeting("Olá, {$pet->tutor->name}!")
            ->line("A próxima dose da {$what} de {$pet->name} vence em ".$record->next_due_on->format('d/m/Y').'.')
            ->line('Agende a aplicação com a gente para manter a proteção em dia.');

        return app(BrandMail::class)->applyForTenant($message, $tenant);
    }
}
