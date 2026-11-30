<?php

namespace App\Modules\Identity\Notifications;

use App\Models\User;
use App\Modules\Tenants\Services\BrandLinks;
use App\Modules\Tenants\Services\BrandMail;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/** Redefinição de senha com a marca e o domínio do revendedor do usuário. */
class ResetPasswordNotification extends ResetPassword
{
    /** @param  User  $notifiable */
    public function resetUrl($notifiable): string
    {
        return app(BrandLinks::class)->frontendUrl($notifiable->reseller_id)
            .'/reset-password?token='.$this->token.'&email='.urlencode($notifiable->getEmailForPasswordReset());
    }

    /** @param  User  $notifiable */
    public function toMail($notifiable): MailMessage
    {
        $minutes = (int) config('auth.passwords.users.expire');
        $message = (new MailMessage)
            ->subject('Redefinição de senha')
            ->greeting("Olá, {$notifiable->name}!")
            ->line('Recebemos um pedido para redefinir a senha da sua conta.')
            ->action('Redefinir senha', $this->resetUrl($notifiable))
            ->line("O link vale por {$minutes} minutos. Se você não pediu, ignore este e-mail: sua senha continua a mesma.");

        return app(BrandMail::class)->apply($message, $notifiable);
    }
}
