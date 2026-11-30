<?php

namespace App\Modules\Tenants\Services;

use App\Models\User;
use App\Modules\Tenants\Models\Brand;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Storage;

/**
 * E-mails com a marca do revendedor do destinatário: nome do remetente, responder-para
 * (e-mail de suporte), logotipo e cor de destaque. O endereço técnico do remetente
 * continua o da plataforma (MAIL_FROM_ADDRESS), para não quebrar SPF/DKIM.
 */
class BrandMail
{
    private const DEFAULT_ACCENT = '#0B1F6B';

    private const DEFAULT_ACCENT_FG = '#FFFFFF';

    /** @return array{name: string, logo_url: ?string, accent: string, accent_fg: string, support_email: ?string} */
    public function brandFor(User $user): array
    {
        return $this->brandForReseller($user->reseller_id);
    }

    /** @return array{name: string, logo_url: ?string, accent: string, accent_fg: string, support_email: ?string} */
    public function brandForReseller(?string $resellerId): array
    {
        $brand = $resellerId ? Brand::withoutGlobalScopes()->where('reseller_id', $resellerId)->first() : null;
        $colors = $brand?->colors ?? [];

        return [
            'name' => $brand?->display_name ?? (string) config('app.name'),
            'logo_url' => $brand?->logo_path ? Storage::disk('public')->url($brand->logo_path) : null,
            'accent' => $colors['accent'] ?? self::DEFAULT_ACCENT,
            'accent_fg' => $colors['accent_fg'] ?? self::DEFAULT_ACCENT_FG,
            'support_email' => $brand?->support_email,
        ];
    }

    public function apply(MailMessage $message, User $user): MailMessage
    {
        return $this->applyBrand($message, $this->brandFor($user));
    }

    /**
     * E-mail de uma empresa para o cliente dela: o nome é o da empresa e as cores, as do revendedor.
     */
    public function applyForTenant(MailMessage $message, Tenant $tenant): MailMessage
    {
        $brand = ['name' => $tenant->trade_name ?: $tenant->legal_name, 'logo_url' => null, 'support_email' => null] + $this->brandForReseller($tenant->reseller_id);

        return $this->applyBrand($message, $brand);
    }

    /** @param  array{name: string, logo_url: ?string, accent: string, accent_fg: string, support_email: ?string}  $brand */
    private function applyBrand(MailMessage $message, array $brand): MailMessage
    {
        $message->from((string) config('mail.from.address'), $brand['name'])
            ->salutation("Equipe {$brand['name']}")
            ->view(['html' => 'mail.branded', 'text' => 'mail.branded-text'], ['brand' => $brand]);

        if ($brand['support_email']) {
            $message->replyTo($brand['support_email'], $brand['name']);
        }

        return $message;
    }
}
