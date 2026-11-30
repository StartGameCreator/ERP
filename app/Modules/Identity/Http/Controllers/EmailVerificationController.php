<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Services\BrandLinks;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class EmailVerificationController
{
    /** Link assinado enviado por e-mail; ao concluir, redireciona para o front-end (domínio do revendedor, se houver). */
    public function verify(Request $request, string $id, string $hash): RedirectResponse
    {
        $user = Str::isUuid($id) ? User::query()->find($id) : null;

        if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            throw new AccessDeniedHttpException('Link de verificação inválido.');
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));
            AuditService::record('auth.email_verified', $user, [], [], [], $user);
        }

        return redirect()->away(app(BrandLinks::class)->frontendUrl($user->reseller_id).'/email-verified');
    }

    public function resend(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return ApiResponse::success(['message' => 'E-mail já verificado.']);
        }
        $user->sendEmailVerificationNotification();

        return ApiResponse::success(['message' => 'E-mail de verificação enviado.']);
    }
}
