<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Identity\Exceptions\AuthFailure;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password as Broker;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/** Aceite do convite (público): cria a senha, confirma o e-mail e ativa a conta. */
class InvitationController
{
    public function accept(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ]);

        $invited = User::query()->where('email', mb_strtolower($data['email']))->where('status', 'invited')->exists();

        $status = $invited ? Broker::broker('invitations')->reset(
            ['email' => mb_strtolower($data['email']), 'password' => $data['password'], 'password_confirmation' => $request->input('password_confirmation'), 'token' => $data['token']],
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                    'status' => 'active',
                    'email_verified_at' => $user->email_verified_at ?? now(),
                ])->save();
                AuditService::record('user.invitation_accepted', $user, [], [], [], $user);
            }
        ) : null;

        if ($status !== Broker::PASSWORD_RESET) {
            throw new AuthFailure('INVALID_INVITATION', 'Convite inválido, expirado ou já utilizado.', 422);
        }

        return ApiResponse::success(['message' => 'Conta ativada. Você já pode entrar.']);
    }
}
