<?php

namespace App\Modules\Identity\Notifications;

use App\Models\User;
use App\Modules\Tenants\Services\BrandLinks;
use App\Modules\Tenants\Services\BrandMail;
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

        $brand = app(BrandMail::class)->brandFor($notifiable)['name'];
        $message = (new MailMessage)
            ->subject("Convite para acessar {$brand}")
            ->greeting("Olá, {$notifiable->name}!")
            ->line("{$this->invitedBy} convidou você para acessar {$brand}.")
            ->action('Criar minha senha', $this->acceptUrl($notifiable))
            ->line("O convite vale por {$days} dias. Se você não esperava este e-mail, ignore-o.");

        return app(BrandMail::class)->apply($message, $notifiable);
    }
}
