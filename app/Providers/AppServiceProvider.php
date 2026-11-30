<?php

namespace App\Providers;

use App\Modules\Fiscal\Nfse\NfseClient;
use App\Modules\Fiscal\Nfse\NfseNacionalClient;
use App\Modules\Fiscal\Sefaz\NfephpSefaz;
use App\Modules\Fiscal\Sefaz\SefazClient;
use App\Modules\Payments\Gateways\MercadoPagoGateway;
use App\Modules\Payments\Gateways\PaymentGateway;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Comunicação com a SEFAZ (os testes trocam por uma SEFAZ simulada).
        $this->app->bind(SefazClient::class, NfephpSefaz::class);
        $this->app->bind(NfseClient::class, NfseNacionalClient::class);
        // HUB de pagamentos: Mercado Pago (os testes trocam por um provedor simulado).
        $this->app->bind(PaymentGateway::class, MercadoPagoGateway::class);
    }

    public function boot(): void
    {
        // Regra padrão de senha da plataforma.
        Password::defaults(fn () => Password::min(10)->letters()->mixedCase()->numbers());

        // Agendamento online (sem login): consultas e gravações (reservar/cancelar) com limites próprios por IP.
        RateLimiter::for('agenda-public', fn (Request $request) => Limit::perMinute(60)->by('agenda-read|'.$request->ip()));
        RateLimiter::for('agenda-booking', fn (Request $request) => Limit::perMinute(15)->by('agenda-write|'.$request->ip()));

        // O link de redefinição de senha aponta para o frontend (SPA).
        ResetPassword::createUrlUsing(function ($user, string $token) {
            return rtrim(config('erp.frontend_url'), '/')
                .'/reset-password?token='.$token
                .'&email='.urlencode($user->getEmailForPasswordReset());
        });
    }
}
