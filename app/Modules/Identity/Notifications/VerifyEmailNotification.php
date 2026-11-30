<?php

namespace App\Modules\Identity\Notifications;

use App\Models\User;
use App\Modules\Tenants\Services\BrandMail;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;

/** Confirmação de e-mail com a marca do revendedor do usuário. */
class VerifyEmailNotification extends VerifyEmail
{
    /** @param  User  $notifiable */
    public function toMail($notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('Confirme seu e-mail')
            ->greeting("Olá, {$notifiable->name}!")
            ->line('Confirme seu endereço de e-mail para concluir o cadastro.')
            ->action('Confirmar e-mail', $this->verificationUrl($notifiable))
            ->line('Se você não criou uma conta, ignore este e-mail.');

        return app(BrandMail::class)->apply($message, $notifiable);
    }
}
