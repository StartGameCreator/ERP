<?php

namespace App\Modules\Agenda\Http\Controllers;

use App\Modules\Agenda\Models\Appointment;
use App\Modules\Agenda\Services\OnlineBooking;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Agendamento online (sem login): o link da filial identifica a empresa por uma função SECURITY DEFINER e a
 * requisição passa a enxergar só os dados dela. O cliente consulta e cancela pelo código recebido.
 */
class PublicBookingController
{
    public function __construct(private OnlineBooking $booking, private TenantContext $context) {}

    public function show(string $slug): JsonResponse
    {
        [$tenant, $branch] = $this->resolve($slug);

        return ApiResponse::success($this->booking->page($tenant, $branch));
    }

    public function slots(Request $request, string $slug): JsonResponse
    {
        [$tenant, $branch] = $this->resolve($slug);
        $data = $request->validate(['product_id' => ['required', 'uuid'], 'date' => ['required', 'date_format:Y-m-d'], 'professional_id' => ['nullable', 'uuid']]);

        return ApiResponse::success($this->booking->slots($tenant, $branch, $data['product_id'], $data['date'], $data['professional_id'] ?? null));
    }

    public function store(Request $request, string $slug): JsonResponse
    {
        [$tenant, $branch] = $this->resolve($slug);
        $data = $request->validate([
            'product_id' => ['required', 'uuid'], 'professional_id' => ['nullable', 'uuid'], 'starts_at' => ['required', 'date'],
            'name' => ['required', 'string', 'min:2', 'max:120'], 'phone' => ['required', 'string', 'regex:/^[\d\s()+-]{10,20}$/'],
            'email' => ['nullable', 'email', 'max:160'], 'notes' => ['nullable', 'string', 'max:255'],
        ], ['phone.regex' => 'Informe o telefone com DDD.']);
        $appointment = $this->booking->book($tenant, $branch, $data);

        return ApiResponse::success($this->present($tenant, $appointment), 201);
    }

    public function booking(string $token): JsonResponse
    {
        [$tenant, $appointment] = $this->byToken($token);

        return ApiResponse::success($this->present($tenant, $appointment));
    }

    public function cancel(string $token): JsonResponse
    {
        [$tenant, $appointment] = $this->byToken($token);

        return ApiResponse::success($this->present($tenant, $this->booking->cancel($tenant, $appointment)));
    }

    /** @return array{0: Tenant, 1: Branch} */
    private function resolve(string $slug): array
    {
        $found = DB::selectOne('select tenant_id, branch_id from erp_resolve_booking(?)', [$slug]);
        abort_if($found === null, 404, 'Agenda não encontrada.');
        $this->context->enterPublicTenant($found->tenant_id);

        return [$this->context->tenant(), Branch::query()->findOrFail($found->branch_id)];
    }

    /** @return array{0: Tenant, 1: Appointment} */
    private function byToken(string $token): array
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{32}$/', $token) === 1, 404);
        $tenantId = DB::selectOne('select erp_resolve_booking_token(?) as id', [$token])?->id;
        abort_if($tenantId === null, 404, 'Agendamento não encontrado.');
        $this->context->enterPublicTenant($tenantId);

        return [$this->context->tenant(), Appointment::query()->with(['product', 'professional'])->where('public_token', $token)->firstOrFail()];
    }

    /** @return array<string, mixed> */
    private function present(Tenant $tenant, Appointment $a): array
    {
        $a->loadMissing(['product', 'professional']);
        $rules = OnlineBooking::rules($tenant);

        return ['token' => $a->public_token, 'status' => $a->status, 'customer_name' => $a->customer_name, 'service' => $a->product->name,
            'professional' => $a->professional->name, 'price_cents' => $a->price_cents, 'starts_at' => $a->starts_at->toIso8601String(), 'ends_at' => $a->ends_at->toIso8601String(),
            'company' => $tenant->trade_name ?: $tenant->legal_name, 'timezone' => $tenant->timezone ?: 'America/Sao_Paulo',
            'can_cancel' => in_array($a->status, ['booked', 'confirmed'], true) && $a->starts_at->copy()->subMinutes($rules['cancel_until_minutes'])->gte(now())];
    }
}
