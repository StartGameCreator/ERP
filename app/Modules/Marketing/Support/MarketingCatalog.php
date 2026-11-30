<?php

namespace App\Modules\Marketing\Support;

/**
 * Ferramentas suportadas (ADR 0031): só IDs com formato conhecido — nunca script livre (evita XSS e tags maliciosas).
 * category: analytics (estatística) ou marketing (anúncios/remarketing), para o consentimento (LGPD).
 */
final class MarketingCatalog
{
    /** @var array<string, array{label: string, pattern: string, example: string, category: string}> */
    public const TAGS = [
        'ga4_id' => ['label' => 'Google Analytics 4 (ID de medição)', 'pattern' => '/^G-[A-Z0-9]{4,12}$/', 'example' => 'G-AB12CD34EF', 'category' => 'analytics'],
        'gtm_id' => ['label' => 'Google Tag Manager (contêiner)', 'pattern' => '/^GTM-[A-Z0-9]{4,10}$/', 'example' => 'GTM-AB12CD3', 'category' => 'marketing'],
        'google_ads_id' => ['label' => 'Google Ads (ID da conta)', 'pattern' => '/^AW-\d{6,12}$/', 'example' => 'AW-123456789', 'category' => 'marketing'],
        'google_ads_label' => ['label' => 'Google Ads (rótulo da conversão de agendamento/cadastro)', 'pattern' => '/^[A-Za-z0-9_-]{6,40}$/', 'example' => 'AbC-D_efG12', 'category' => 'marketing'],
        'meta_pixel_id' => ['label' => 'Meta Pixel (Facebook/Instagram)', 'pattern' => '/^\d{10,20}$/', 'example' => '123456789012345', 'category' => 'marketing'],
        'tiktok_pixel_id' => ['label' => 'TikTok Pixel', 'pattern' => '/^[A-Z0-9]{15,25}$/', 'example' => 'C1A2B3C4D5E6F7G8H9I0', 'category' => 'marketing'],
        'clarity_id' => ['label' => 'Microsoft Clarity (projeto)', 'pattern' => '/^[a-z0-9]{6,15}$/', 'example' => 'abc123defg', 'category' => 'analytics'],
        'bing_uet_id' => ['label' => 'Microsoft Advertising (tag UET)', 'pattern' => '/^\d{4,12}$/', 'example' => '12345678', 'category' => 'marketing'],
        'linkedin_partner_id' => ['label' => 'LinkedIn Insight Tag (partner ID)', 'pattern' => '/^\d{4,10}$/', 'example' => '1234567', 'category' => 'marketing'],
        'pinterest_tag_id' => ['label' => 'Pinterest Tag', 'pattern' => '/^\d{10,16}$/', 'example' => '2612345678901', 'category' => 'marketing'],
    ];

    /** Verificações de propriedade do site (só no domínio da plataforma/revendedor). */
    public const VERIFICATIONS = [
        'google_meta' => ['label' => 'Google Search Console — código da meta tag (content)', 'pattern' => '/^[A-Za-z0-9_-]{20,60}$/', 'example' => 'aBcD1234…'],
        'google_file' => ['label' => 'Google Search Console — nome do arquivo HTML', 'pattern' => '/^google[a-f0-9]{16}\.html$/', 'example' => 'google1a2b3c4d5e6f7a8b.html'],
        'bing' => ['label' => 'Bing Webmaster Tools — código (msvalidate.01 / BingSiteAuth.xml)', 'pattern' => '/^[A-F0-9]{32}$/', 'example' => '0123456789ABCDEF0123456789ABCDEF'],
        'meta_domain' => ['label' => 'Meta — verificação de domínio (facebook-domain-verification)', 'pattern' => '/^[a-z0-9]{20,40}$/', 'example' => 'abc123def456ghi789jkl012'],
        'pinterest' => ['label' => 'Pinterest — verificação (p:domain_verify)', 'pattern' => '/^[a-f0-9]{32}$/', 'example' => '0123456789abcdef0123456789abcdef'],
    ];
}
