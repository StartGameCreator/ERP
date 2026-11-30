<?php

namespace App\Modules\Tenants\Http\Controllers;

use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Brand;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Support\TenancyPresenter;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Marca White Label do revendedor: nome, cores, tema, logotipo e favicon.
 * A personalização é só visual: nenhum campo daqui altera permissões ou regras de segurança.
 */
class BrandController
{
    private const COLOR_KEYS = ['accent', 'accent_hover', 'accent_fg', 'accent_soft'];

    private const MIN_CONTRAST = 4.5; // WCAG AA para texto normal

    public function __construct(private TenantContext $context) {}

    /** Marca do domínio acessado (público: usada na tela de login antes da autenticação). */
    public function current(): JsonResponse
    {
        $resellerId = $this->context->domainResellerId();
        $brand = $resellerId ? Brand::withoutGlobalScopes()->where('reseller_id', $resellerId)->first() : null;

        return ApiResponse::success(TenancyPresenter::brand($brand));
    }

    public function show(string $resellerId): JsonResponse
    {
        return ApiResponse::success(TenancyPresenter::brand($this->brandOf($resellerId)));
    }

    public function update(Request $request, string $resellerId): JsonResponse
    {
        $brand = $this->brandOf($resellerId);
        $hex = 'regex:/^#[0-9A-Fa-f]{6}$/';

        $data = $request->validate([
            'display_name' => ['required', 'string', 'max:100'],
            'support_email' => ['nullable', 'email', 'max:255'],
            'default_theme' => ['required', Rule::in(['light', 'dark', 'system'])],
            'colors' => ['nullable', 'array:'.implode(',', self::COLOR_KEYS)],
            'colors.*' => ['nullable', 'string', $hex],
        ]);

        $colors = array_map(fn ($c) => Str::upper($c), array_filter($data['colors'] ?? []));
        $this->ensureReadable($colors);

        $brand->fill([
            'display_name' => $data['display_name'],
            'support_email' => $data['support_email'] ?? null,
            'default_theme' => $data['default_theme'],
            'colors' => $colors,
        ])->save();

        return ApiResponse::success(TenancyPresenter::brand($brand));
    }

    /** Envia logotipo ou favicon. SVG é recusado (pode conter script). */
    public function uploadAsset(Request $request, string $resellerId, string $asset): JsonResponse
    {
        $brand = $this->brandOf($resellerId);
        $request->validate([
            'file' => ['required', 'file', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024', 'dimensions:max_width=2048,max_height=2048'],
        ]);

        $column = $asset === 'logo' ? 'logo_path' : 'favicon_path';
        $disk = Storage::disk('public');
        $old = $brand->getAttribute($column);

        $path = $request->file('file')->store("brands/{$brand->reseller_id}", 'public');
        $brand->forceFill([$column => $path])->save();

        if ($old && $old !== $path) {
            $disk->delete($old);
        }

        return ApiResponse::success(TenancyPresenter::brand($brand));
    }

    /** O revendedor fora do escopo do usuário resulta em 404 (não revela que existe). */
    private function brandOf(string $resellerId): Brand
    {
        $reseller = Reseller::findOrFail($resellerId);

        return Brand::withoutGlobalScopes()->firstOrCreate(['reseller_id' => $reseller->id], ['display_name' => $reseller->name]);
    }

    /** @param  array<string,string>  $colors */
    private function ensureReadable(array $colors): void
    {
        if (! isset($colors['accent'], $colors['accent_fg'])) {
            return;
        }
        $ratio = $this->contrast($colors['accent'], $colors['accent_fg']);
        if ($ratio < self::MIN_CONTRAST) {
            throw ValidationException::withMessages([
                'colors.accent_fg' => sprintf('Contraste insuficiente entre a cor de destaque e o texto (%.1f:1; mínimo 4,5:1).', $ratio),
            ]);
        }
    }

    private function contrast(string $a, string $b): float
    {
        $la = $this->luminance($a);
        $lb = $this->luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    private function luminance(string $hex): float
    {
        $channel = function (string $part): float {
            $c = hexdec($part) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel(substr($hex, 1, 2)) + 0.7152 * $channel(substr($hex, 3, 2)) + 0.0722 * $channel(substr($hex, 5, 2));
    }
}
