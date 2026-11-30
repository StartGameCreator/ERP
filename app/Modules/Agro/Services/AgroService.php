<?php

namespace App\Modules\Agro\Services;

use App\Modules\Agro\Models\Farm;
use App\Modules\Agro\Models\Field;
use App\Modules\Agro\Models\Operation;
use App\Modules\Agro\Models\OperationInput;
use App\Modules\Agro\Models\Planting;
use App\Modules\Agro\Models\Season;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Inventory\Services\Quantity;
use App\Modules\Inventory\Services\StockService;
use App\Modules\MasterData\Models\Product;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lavoura: plantio por talhão, caderno de campo (insumos baixam do estoque da fazenda, custo de serviços, carência dos
 * defensivos) e colheita (entra no estoque), com o resultado da safra.
 */
class AgroService
{
    public function __construct(private StockService $stock) {}

    /** @param  array{field_id: string, area_ha: numeric-string|float, variety?: ?string, planted_on?: ?string}  $data */
    public function plant(Season $season, array $data, ?Planting $planting = null): Planting
    {
        $this->ensureOpen($season);
        $field = Field::query()->where('farm_id', $season->farm_id)->where('active', true)->find($data['field_id'])
            ?? throw ValidationException::withMessages(['field_id' => 'Talhão não encontrado nesta fazenda.']);
        if (bccomp((string) $data['area_ha'], (string) $field->area_ha, 4) > 0) {
            throw ValidationException::withMessages(['area_ha' => "O talhão {$field->name} tem ".self::ha($field->area_ha).'.']);
        }
        $taken = Planting::query()->where('season_id', $season->id)->where('field_id', $field->id)->when($planting, fn ($q) => $q->whereKeyNot($planting->id))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['field_id' => "O talhão {$field->name} já está nesta safra."]);
        }
        $planting ??= new Planting(['tenant_id' => $season->tenant_id, 'season_id' => $season->id]);
        $planting->fill(['field_id' => $field->id, 'area_ha' => $data['area_ha'], 'variety' => $data['variety'] ?? null, 'planted_on' => $data['planted_on'] ?? null])->save();

        return $planting;
    }

    /**
     * Lança a operação do caderno de campo.
     *
     * @param  array{kind: string, performed_on: string, area_ha?: mixed, service_cost_cents?: ?int, safety_interval_days?: ?int, harvested_quantity?: mixed,
     *               operator?: ?string, agronomist?: ?string, notes?: ?string, override_reason?: ?string,
     *               inputs?: list<array{product_id: string, quantity: mixed}>}  $data
     */
    public function record(Planting $planting, array $data): Operation
    {
        $season = Season::query()->findOrFail($planting->season_id);
        $this->ensureOpen($season);
        $farm = Farm::query()->findOrFail($season->farm_id);
        $kind = $data['kind'];
        $on = Carbon::parse($data['performed_on']);
        if ($on->lt($season->starts_on)) {
            throw ValidationException::withMessages(['performed_on' => 'A data é anterior ao início da safra.']);
        }
        $area = (string) ($data['area_ha'] ?? $planting->area_ha);
        if (bccomp($area, (string) $planting->area_ha, 4) > 0 || bccomp($area, '0', 4) <= 0) {
            throw ValidationException::withMessages(['area_ha' => 'A área da operação vai de 0 até a área plantada ('.self::ha($planting->area_ha).').']);
        }
        if ($kind === 'spraying' && ! isset($data['safety_interval_days'])) {
            throw ValidationException::withMessages(['safety_interval_days' => 'Informe a carência do produto (dias até poder colher; 0 se não houver).']);
        }

        $harvest = null;
        if ($kind === 'harvest') {
            $product = Product::query()->findOrFail($season->product_id);
            $harvest = Quantity::of($data['harvested_quantity'] ?? null, (int) ($product->unit?->decimals ?? 3), 'harvested_quantity');
            if (! Quantity::isPositive($harvest)) {
                throw ValidationException::withMessages(['harvested_quantity' => 'Informe a quantidade colhida.']);
            }
            $this->checkSafetyInterval($planting, $on, $data['override_reason'] ?? null);
        }
        $inputs = collect($data['inputs'] ?? [])->filter(fn ($i) => ! empty($i['product_id']));

        return DB::transaction(function () use ($planting, $season, $farm, $kind, $on, $area, $data, $harvest, $inputs) {
            $operation = Operation::create([
                'tenant_id' => $planting->tenant_id, 'planting_id' => $planting->id, 'kind' => $kind, 'performed_on' => $on->toDateString(), 'area_ha' => $area,
                'service_cost_cents' => max(0, (int) ($data['service_cost_cents'] ?? 0)), 'safety_interval_days' => $kind === 'spraying' ? (int) $data['safety_interval_days'] : null,
                'harvested_quantity' => $harvest, 'operator' => $data['operator'] ?? null, 'agronomist' => $data['agronomist'] ?? null,
                'notes' => trim(($data['notes'] ?? '').(! empty($data['override_reason']) ? "\nColheita dentro da carência: {$data['override_reason']}" : '')) ?: null,
                'user_id' => Auth::id(),
            ]);
            foreach ($inputs->values() as $n => $input) {
                $product = Product::query()->with('unit')->where('type', 'product')->find($input['product_id'])
                    ?? throw ValidationException::withMessages(["inputs.{$n}.product_id" => 'Insumo não encontrado (use produtos com estoque).']);
                $quantity = Quantity::of($input['quantity'] ?? null, (int) ($product->unit?->decimals ?? 3), "inputs.{$n}.quantity");
                if (! Quantity::isPositive($quantity)) {
                    throw ValidationException::withMessages(["inputs.{$n}.quantity" => "Informe a quantidade de {$product->name}."]);
                }
                OperationInput::create(['tenant_id' => $operation->tenant_id, 'operation_id' => $operation->id, 'product_id' => $product->id,
                    'quantity' => $quantity, 'unit_cost_cents' => (int) $product->cost_cents]);
                $this->stock->move($product, $farm->branch_id, 'out', 'field_use', $quantity, (int) $product->cost_cents, $operation,
                    Operation::KINDS[$kind].' — '.$season->name);
            }
            if ($harvest !== null) {
                // Custo da produção até aqui ÷ tudo o que já foi colhido (valoriza a entrada no estoque).
                $summary = $this->summary($season);
                $unitCost = (int) round($summary['total_cost_cents'] / max(0.001, (float) $summary['harvested_quantity']));
                $this->stock->move(Product::query()->findOrFail($season->product_id), $farm->branch_id, 'in', 'harvest', $harvest, $unitCost, $operation, 'Colheita — '.$season->name);
            }
            if (! empty($data['override_reason'])) {
                AuditService::record('agro.harvest_within_safety_interval', null, [], ['operation_id' => $operation->id, 'reason' => $data['override_reason']]);
            }

            return $operation->load('inputs');
        });
    }

    /** Estorna a operação lançada por engano: devolve os insumos ao estoque e tira a produção colhida. */
    public function cancel(Operation $operation, string $reason): Operation
    {
        if ($operation->canceled_at !== null) {
            throw ValidationException::withMessages(['operation' => 'Operação já estornada.']);
        }
        $planting = Planting::query()->findOrFail($operation->planting_id);
        $season = Season::query()->findOrFail($planting->season_id);
        $this->ensureOpen($season);
        $farm = Farm::query()->findOrFail($season->farm_id);

        return DB::transaction(function () use ($operation, $season, $farm, $reason) {
            foreach ($operation->inputs as $input) {
                $this->stock->move(Product::query()->findOrFail($input->product_id), $farm->branch_id, 'in', 'field_reversal', (string) $input->quantity, $input->unit_cost_cents, $operation, "Estorno: {$reason}");
            }
            if ($operation->harvested_quantity !== null) {
                $this->stock->move(Product::query()->findOrFail($season->product_id), $farm->branch_id, 'out', 'field_reversal', (string) $operation->harvested_quantity, null, $operation, "Estorno: {$reason}");
            }
            $operation->forceFill(['canceled_at' => now(), 'cancel_reason' => mb_substr($reason, 0, 255)])->save();
            AuditService::record('agro.operation_canceled', null, [], ['operation_id' => $operation->id, 'reason' => $reason]);

            return $operation;
        });
    }

    /**
     * Resultado da safra: por talhão e no total — área, custo de insumos e serviços, custo/ha, produção, produtividade
     * (por ha, comparada à meta) e custo por unidade colhida. Operações estornadas não contam.
     *
     * @return array{area_ha: string, inputs_cost_cents: int, services_cost_cents: int, total_cost_cents: int, cost_per_ha_cents: int, harvested_quantity: string,
     *               yield_per_ha: ?string, target_yield: ?string, cost_per_unit_cents: ?int, plantings: list<array<string, mixed>>, by_kind: array<string, int>}
     */
    public function summary(Season $season): array
    {
        $plantings = Planting::query()->with('field')->where('season_id', $season->id)->get();
        $operations = Operation::query()->with('inputs')->whereIn('planting_id', $plantings->pluck('id'))->whereNull('canceled_at')->get();
        $rows = [];
        $byKind = [];
        foreach ($plantings as $p) {
            $ops = $operations->where('planting_id', $p->id);
            $inputs = (int) $ops->sum(fn (Operation $o) => $o->inputs->sum(fn (OperationInput $i) => Quantity::times((string) $i->quantity, $i->unit_cost_cents)));
            $services = (int) $ops->sum('service_cost_cents');
            $harvested = $ops->reduce(fn ($carry, Operation $o) => bcadd($carry, (string) ($o->harvested_quantity ?? '0'), 3), '0');
            foreach ($ops as $o) {
                $byKind[$o->kind] = ($byKind[$o->kind] ?? 0) + $o->service_cost_cents + (int) $o->inputs->sum(fn (OperationInput $i) => Quantity::times((string) $i->quantity, $i->unit_cost_cents));
            }
            $rows[] = ['planting_id' => $p->id, 'field' => $p->field->name, 'area_ha' => (string) $p->area_ha, 'inputs_cost_cents' => $inputs, 'services_cost_cents' => $services,
                'total_cost_cents' => $inputs + $services, 'harvested_quantity' => $harvested, 'yield_per_ha' => bccomp((string) $p->area_ha, '0', 4) > 0 ? bcdiv($harvested, (string) $p->area_ha, 2) : null];
        }
        $area = array_reduce($rows, fn ($c, $r) => bcadd($c, $r['area_ha'], 4), '0');
        $inputs = array_sum(array_column($rows, 'inputs_cost_cents'));
        $services = array_sum(array_column($rows, 'services_cost_cents'));
        $harvested = array_reduce($rows, fn ($c, $r) => bcadd($c, $r['harvested_quantity'], 3), '0');
        $hasArea = bccomp($area, '0', 4) > 0;

        return [
            'area_ha' => $area, 'inputs_cost_cents' => $inputs, 'services_cost_cents' => $services, 'total_cost_cents' => $inputs + $services,
            'cost_per_ha_cents' => $hasArea ? (int) round(($inputs + $services) / (float) $area) : 0, 'harvested_quantity' => $harvested,
            'yield_per_ha' => $hasArea ? bcdiv($harvested, $area, 2) : null, 'target_yield' => $season->target_yield !== null ? (string) $season->target_yield : null,
            'cost_per_unit_cents' => bccomp($harvested, '0', 3) > 0 ? (int) round(($inputs + $services) / (float) $harvested) : null,
            'plantings' => $rows, 'by_kind' => $byKind,
        ];
    }

    /** Colher antes do fim da carência de uma pulverização exige justificativa (fica no caderno e na auditoria). */
    private function checkSafetyInterval(Planting $planting, Carbon $harvestOn, ?string $override): void
    {
        $blocking = Operation::query()->where('planting_id', $planting->id)->where('kind', 'spraying')->whereNull('canceled_at')->where('safety_interval_days', '>', 0)->get()
            ->first(fn (Operation $o) => $o->performed_on->copy()->addDays($o->safety_interval_days)->gt($harvestOn));
        if ($blocking !== null && trim((string) $override) === '') {
            $free = $blocking->performed_on->copy()->addDays($blocking->safety_interval_days)->format('d/m/Y');
            throw ValidationException::withMessages(['performed_on' => "Carência da pulverização de {$blocking->performed_on->format('d/m/Y')} vai até {$free}. Informe a justificativa para colher antes."]);
        }
    }

    private function ensureOpen(Season $season): void
    {
        if ($season->status !== 'active') {
            throw ValidationException::withMessages(['season' => 'Safra encerrada: reabra para lançar.']);
        }
    }

    private static function ha(mixed $area): string
    {
        return number_format((float) $area, 2, ',', '.').' ha';
    }
}
