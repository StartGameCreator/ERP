<?php

namespace App\Modules\Identity\Notifications;

use App\Models\User;
use App\Modules\Tenants\Services\BrandLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Convite para criar a senha e entrar no sistema (processado pela fila). */
class UserInvitation extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $token, public string $invitedBy) {}

    /** @return array<int,string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function acceptUrl(User $user): string
    {
        return app(BrandLinks::class)->frontendUrl($user->reseller_id)
            .'/accept-invitation?token='.$this->token.'&email='.urlencode($user->email);
    }

    public function toMail(User $notifiable): MailMessage
    {
        $days = intdiv((int) config('erp.invitation_expire'), 1440);

        return (new MailMessage)
            ->subject('Você foi convidado(a) para o sistema')
            ->greeting("Olá, {$notifiable->name}!")
            ->line("{$this->invitedBy} convidou você para acessar o sistema.")
            ->action('Criar minha senha', $this->acceptUrl($notifiable))
            ->line("O convite vale por {$days} dias. Se você não esperava este e-mail, ignore-o.");
    }
}
