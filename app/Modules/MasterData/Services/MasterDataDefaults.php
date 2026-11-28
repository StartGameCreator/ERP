<?php

namespace App\Modules\MasterData\Services;

use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\MasterData\Models\PaymentTerm;
use App\Modules\MasterData\Models\PriceTable;
use App\Modules\MasterData\Models\Unit;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Database\Eloquent\Model;

/** Cadastro inicial de toda empresa: unidades, formas e condições de pagamento e a tabela "Varejo". Idempotente. */
class MasterDataDefaults
{
    private const UNITS = [['UN', 'Unidade', 0], ['KG', 'Quilograma', 3], ['G', 'Grama', 0], ['L', 'Litro', 3], ['ML', 'Mililitro', 0], ['M', 'Metro', 2], ['CX', 'Caixa', 0], ['PC', 'Pacote', 0], ['H', 'Hora', 2]];

    private const METHODS = [['Dinheiro', 'cash'], ['Pix', 'pix'], ['Cartão de crédito', 'credit_card'], ['Cartão de débito', 'debit_card'], ['Boleto', 'boleto'], ['Transferência', 'transfer']];

    private const TERMS = [['À vista', [0]], ['30 dias', [30]], ['30/60', [30, 60]], ['30/60/90', [30, 60, 90]]];

    public function seed(Tenant $tenant): void
    {
        // Carga inicial automática: sem trilha de auditoria linha a linha (a criação da empresa já é auditada).
        Model::withoutEvents(fn () => $this->create($tenant));
    }

    private function create(Tenant $tenant): void
    {
        $scope = ['tenant_id' => $tenant->id];
        foreach (self::UNITS as [$code, $name, $decimals]) {
            Unit::withoutGlobalScopes()->firstOrCreate($scope + ['code' => $code], ['name' => $name, 'decimals' => $decimals]);
        }
        foreach (self::METHODS as [$name, $type]) {
            PaymentMethod::withoutGlobalScopes()->firstOrCreate($scope + ['name' => $name], ['type' => $type]);
        }
        foreach (self::TERMS as [$name, $installments]) {
            PaymentTerm::withoutGlobalScopes()->firstOrCreate($scope + ['name' => $name], ['installments' => $installments]);
        }
        if (! PriceTable::withoutGlobalScopes()->where('tenant_id', $tenant->id)->exists()) {
            PriceTable::withoutGlobalScopes()->create($scope + ['name' => 'Varejo', 'is_default' => true]);
        }
    }
}
