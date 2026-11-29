<?php

namespace Tests\Feature\Agenda;

use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** RLS da Agenda em SQL direto, com papel restrito: cada empresa vê só os próprios profissionais, horários e agendamentos. */
class AgendaRowLevelSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([$this->a = Tenant::factory()->create(), Tenant::factory()->create()] as $tenant) {
            $branch = Branch::factory()->for($tenant)->create();
            $product = Product::factory()->create(['tenant_id' => $tenant->id, 'type' => 'service']);
            $pro = (string) Str::uuid();
            $base = ['tenant_id' => $tenant->id, 'created_at' => now(), 'updated_at' => now()];
            DB::table('agenda_professionals')->insert($base + ['id' => $pro, 'branch_id' => $branch->id, 'name' => 'p']);
            DB::table('agenda_professional_services')->insert($base + ['id' => (string) Str::uuid(), 'professional_id' => $pro, 'product_id' => $product->id]);
            DB::table('agenda_working_hours')->insert($base + ['id' => (string) Str::uuid(), 'professional_id' => $pro, 'weekday' => 1, 'starts' => '09:00', 'ends' => '18:00']);
            DB::table('agenda_blocks')->insert($base + ['id' => (string) Str::uuid(), 'professional_id' => $pro, 'starts_at' => now(), 'ends_at' => now()->addHour()]);
            DB::table('agenda_appointments')->insert($base + ['id' => (string) Str::uuid(), 'branch_id' => $branch->id, 'professional_id' => $pro, 'product_id' => $product->id,
                'customer_name' => 'c', 'starts_at' => now(), 'ends_at' => now()->addHour(), 'price_cents' => 100]);
        }
        $role = 'erp_rls_agenda_'.Str::lower(Str::random(6));
        DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOBYPASSRLS");
        DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role}");
        DB::statement("SET LOCAL ROLE {$role}");
        DB::select("select set_config('app.tenant_id', ?, true), set_config('app.reseller_id', ?, true), set_config('app.is_platform', 'off', true)", [$this->a->id, $this->a->reseller_id]);
    }

    /** @return array<int, array{0: string}> */
    public static function tables(): array
    {
        return array_map(fn ($t) => [$t], ['agenda_professionals', 'agenda_professional_services', 'agenda_working_hours', 'agenda_blocks', 'agenda_appointments']);
    }

    #[DataProvider('tables')]
    public function test_empresa_so_ve_os_proprios_registros(string $table): void
    {
        $this->assertSame([$this->a->id], DB::table($table)->distinct()->pluck('tenant_id')->all());
    }
}
