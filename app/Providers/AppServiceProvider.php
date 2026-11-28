<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Regra padrão de senha da plataforma.
        Password::defaults(fn () => Password::min(10)->letters()->mixedCase()->numbers());

        // O link de redefinição de senha aponta para o frontend (SPA).
        ResetPassword::createUrlUsing(function ($user, string $token) {
            return rtrim(config('erp.frontend_url'), '/')
                .'/reset-password?token='.$token
                .'&email='.urlencode($user->getEmailForPasswordReset());
        });
    }
}
