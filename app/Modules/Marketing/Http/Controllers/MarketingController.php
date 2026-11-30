<?php

namespace App\Modules\Marketing\Http\Controllers;

use App\Modules\Marketing\Services\MarketingService;
use App\Modules\Marketing\Support\MarketingCatalog;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Marketing e rastreamento do nível do usuário (plataforma, revendedor ou empresa) e a leitura pública. */
class MarketingController
{
    public function __construct(private MarketingService $marketing, private TenantContext $context) {}

    public function show(): JsonResponse
    {
        return ApiResponse::success($this->present());
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['tags' => ['present', 'array'], 'verifications' => ['nullable', 'array'], 'consent' => ['nullable', 'array'],
            'tags.*' => ['nullable', 'string', 'max:64'], 'verifications.*' => ['nullable', 'string', 'max:80'], 'consent.policy_url' => ['nullable', 'string', 'max:255']]);
        $this->marketing->save($data);

        return ApiResponse::success($this->present());
    }

    /** Público (sem login): o que a página precisa carregar. slug = página de agendamento online da empresa. */
    public function public(Request $request): JsonResponse
    {
        $slug = $request->validate(['slug' => ['nullable', 'string', 'regex:/^[a-z0-9-]{3,40}$/']])['slug'] ?? null;
        $tenantId = $slug ? DB::selectOne('SELECT tenant_id FROM erp_resolve_booking(?)', [$slug])?->tenant_id : null;
        if ($slug && ! $tenantId) {
            return ApiResponse::success(['tags' => (object) [], 'consent' => (object) []]);
        }
        $config = $this->marketing->public($this->context->domainResellerId(), $tenantId);

        return ApiResponse::success(['tags' => (object) $config['tags'], 'consent' => (object) $config['consent']]);
    }

    /** @return array<string, mixed> */
    private function present(): array
    {
        [, , $level] = $this->marketing->owner();
        $s = $this->marketing->current();

        return [
            'level' => $level, 'tags' => (object) ($s->tags ?? []), 'verifications' => (object) ($s->verifications ?? []), 'consent' => (object) ($s->consent ?? []),
            'catalog' => [
                'tags' => collect(MarketingCatalog::TAGS)->map(fn ($t, $k) => ['key' => $k, 'label' => $t['label'], 'example' => $t['example'], 'category' => $t['category']])->values(),
                'verifications' => $level === 'tenant' ? [] : collect(MarketingCatalog::VERIFICATIONS)->map(fn ($t, $k) => ['key' => $k, 'label' => $t['label'], 'example' => $t['example']])->values(),
            ],
        ];
    }
}
