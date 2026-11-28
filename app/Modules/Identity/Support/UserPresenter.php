<?php

namespace App\Modules\Identity\Support;

use App\Models\User;

class UserPresenter
{
    public static function toArray(User $user): array
    {
        $profile = $user->profile;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified' => $user->hasVerifiedEmail(),
            'mfa_enabled' => $user->hasMfa(),
            'is_platform_admin' => (bool) $user->is_platform_admin,
            'reseller_id' => $user->reseller_id,
            'tenant_id' => $user->tenant_id,
            'profile' => [
                'phone' => $profile?->phone,
                'locale' => $profile?->locale ?? 'pt_BR',
                'timezone' => $profile?->timezone ?? 'America/Sao_Paulo',
                'preferences' => $profile?->preferences ?? ['theme' => 'system'],
            ],
            'permissions' => $user->is_platform_admin ? ['*'] : $user->permissionCodes()->values()->all(),
            // Módulos liberados pelo plano (Fase 5): plataforma, todos; empresa/revendedor, os do plano.
            'modules' => $user->is_platform_admin
                ? array_keys((array) config('erp.modules'))
                : array_values(($user->tenant_id ? $user->tenant?->modules : $user->reseller?->modules) ?? []),
        ];
    }
}
