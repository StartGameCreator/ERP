<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Identity\Exceptions\AuthFailure;
use App\Modules\Identity\Notifications\SecurityAlert;
use App\Modules\Identity\Services\SessionRegistry;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password as Broker;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\PersonalAccessToken;

class PasswordController
{
    /** Resposta sempre genérica: não revela se o e-mail existe. */
    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);

        Broker::sendResetLink(['email' => mb_strtolower($data['email'])]);

        return ApiResponse::success(['message' => 'Se o e-mail estiver cadastrado, enviaremos as instruções de redefinição.']);
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ]);

        $status = Broker::reset(
            ['email' => mb_strtolower($data['email']), 'password' => $data['password'], 'password_confirmation' => $request->input('password_confirmation'), 'token' => $data['token']],
            function (User $user, string $password) {
                $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
                $user->tokens()->delete(); // encerra todos os dispositivos (aplicativos)
                app(SessionRegistry::class)->revokeAll($user); // e todas as sessões de navegador
                event(new PasswordReset($user));
                AuditService::record('auth.password_reset', $user, [], [], [], $user);
                SecurityAlert::notify($user, 'auth.password_reset', 'Senha redefinida', 'A senha da sua conta foi redefinida e todas as sessões foram encerradas.');
            }
        );

        if ($status !== Broker::PASSWORD_RESET) {
            throw new AuthFailure('INVALID_RESET_TOKEN', 'Link de redefinição inválido ou expirado.', 422);
        }

        return ApiResponse::success(['message' => 'Senha redefinida com sucesso.']);
    }

    public function change(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', Password::defaults()],
        ]);

        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            throw new AuthFailure('INVALID_CURRENT_PASSWORD', 'Senha atual incorreta.', 422);
        }

        $user->forceFill(['password' => $data['password']])->save();

        // Mantém só o dispositivo atual (se for token); revoga os demais.
        $current = $user->currentAccessToken();
        $user->tokens()
            ->when($current instanceof PersonalAccessToken, fn ($q) => $q->where('id', '!=', $current->id))
            ->delete();

        AuditService::record('auth.password_changed', $user, [], [], [], $user);
        app(SessionRegistry::class)->revokeOthers($user, $request->hasSession() ? $request->session()->getId() : null);
        SecurityAlert::notify($user, 'auth.password_changed', 'Senha alterada', 'A senha da sua conta foi alterada. Se não foi você, redefina a senha imediatamente.', $request);

        return ApiResponse::success(['message' => 'Senha alterada.']);
    }
}
