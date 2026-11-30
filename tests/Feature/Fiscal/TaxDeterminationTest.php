<?php

namespace Tests\Feature\Fiscal;

use App\Modules\MasterData\Models\Product;

/** Simulador: tributação determinada pelas regras-base de GO/DF e pelas exceções da empresa. */
class TaxDeterminationTest extends FiscalTestCase
{
    public function test_simples_venda_interna_a_contribuinte_em_go(): void
    {
        $this->regime('simples', ['simples_annexes' => ['I']]);

        $this->simulate('sale', ['person_id' => $this->contributorGo->id])->assertOk()
            ->assertJsonPath('data.errors', [])
            ->assertJsonPath('data.icms.code_type', 'csosn')
            ->assertJsonPath('data.icms.code', '102')
            ->assertJsonPath('data.icms.taxed', false)
            ->assertJsonPath('data.cfop.code', '5102')
            ->assertJsonPath('data.pis_cofins.cst', '49')
            ->assertJsonPath('data.ibs_cbs', null)
            ->assertJsonPath('data.difal', null);
    }

    public function test_lucro_real_venda_de_go_para_consumidor_final_no_df(): void
    {
        $this->regime('real', ['irpj_period' => 'quarterly']);

        $response = $this->simulate('sale', ['person_id' => $this->consumerDf->id])->assertOk()
            ->assertJsonPath('data.errors', [])
            ->assertJsonPath('data.icms.code', '00')
            ->assertJsonPath('data.icms.rate', '12.0000')
            ->assertJsonPath('data.cfop.code', '6108')
            ->assertJsonPath('data.difal.payer', 'sender')
            ->assertJsonPath('data.difal.destination_rate', '20.0000')
            ->assertJsonPath('data.pis_cofins.cst', '01')
            ->assertJsonPath('data.pis_cofins.pis_rate', '1.65')
            ->assertJsonPath('data.pis_cofins.cofins_rate', '7.60')
            ->assertJsonPath('data.ibs_cbs.cbs_rate', '0.90')
            ->assertJsonPath('data.ibs_cbs.ibs_uf_rate', '0.10')
            ->assertJsonPath('data.icms.rule.source', 'platform')
            ->assertJsonPath('data.icms.rule.matched', ['operation_kind', 'uf_origin']);
        $this->assertContains('Alíquota interna de DF (20%) ainda não foi conferida pelo contador.', $response->json('data.warnings'));
        $this->assertContains('Regra de ICMS "Venda tributada (GO)" ainda não foi conferida pelo contador.', $response->json('data.warnings'));
    }

    public function test_importado_vai_a_4_porcento_so_na_interestadual(): void
    {
        $this->regime('presumido');
        $this->pao->forceFill(['origin' => 1])->save();
        $contributorDf = $this->consumerDf->replicate()->fill(['name' => 'Atacado DF', 'ie_indicator' => 1, 'state_registration' => '0730000100109']);
        $contributorDf->save();

        $this->simulate('sale', ['person_id' => $contributorDf->id])->assertOk()
            ->assertJsonPath('data.icms.rate', '4.0000')->assertJsonPath('data.cfop.code', '6102')->assertJsonPath('data.difal', null);
        $this->simulate('sale', ['person_id' => $this->contributorGo->id])->assertOk()
            ->assertJsonPath('data.icms.rate', '19.0000')->assertJsonPath('data.pis_cofins.pis_rate', '0.65');
    }

    public function test_st_da_empresa_com_mva_ajustada_muda_cst_e_cfop(): void
    {
        $this->regime('real', ['irpj_period' => 'quarterly']);
        $contributorDf = $this->consumerDf->replicate()->fill(['name' => 'Atacado DF', 'ie_indicator' => 1, 'state_registration' => '0730000100109']);
        $contributorDf->save();
        $this->companyRule('icms_st', ['name' => 'ST pães para o DF', 'ncm_prefix' => '1905', 'uf_destination' => 'DF', 'result' => ['mva_pct' => '40', 'adjust_mva' => true, 'internal_rate' => 'auto']]);

        // MVA ajustada = [(1 + 0,40) × (1 − 0,12) / (1 − 0,20)] − 1 = 54%.
        $this->simulate('sale', ['person_id' => $contributorDf->id])->assertOk()
            ->assertJsonPath('data.errors', [])
            ->assertJsonPath('data.icms_st.mva_pct', '40.0000')
            ->assertJsonPath('data.icms_st.mva_adjusted_pct', '54.0000')
            ->assertJsonPath('data.icms_st.internal_rate', '20.0000')
            ->assertJsonPath('data.icms.code', '10')
            ->assertJsonPath('data.cfop.code', '6403');
    }

    public function test_mercadoria_ja_tributada_por_st_sai_com_cst_60_e_cfop_5405(): void
    {
        $this->regime('presumido');
        $this->companyRule('icms', ['name' => 'Pão com ST retido na compra', 'ncm_prefix' => '19059090', 'operation_kind' => 'sale', 'result' => ['cst' => '60', 'csosn' => '500', 'rate' => '0']]);

        $this->simulate('sale', ['person_id' => $this->contributorGo->id])->assertOk()
            ->assertJsonPath('data.icms.code', '60')
            ->assertJsonPath('data.icms.rule.source', 'company')
            ->assertJsonPath('data.cfop.code', '5405');
    }

    public function test_transferencia_interna_nao_incide_e_interestadual_transfere_credito(): void
    {
        $this->regime('real', ['irpj_period' => 'quarterly']);
        $goBranch = $this->branch2->replicate()->fill(['name' => 'Anápolis', 'code' => 'F09', 'uf' => 'GO']);
        $goBranch->save();

        $this->simulate('transfer', ['destination_branch_id' => $this->branch2->id])->assertOk()
            ->assertJsonPath('data.icms.code', '00')->assertJsonPath('data.icms.rate', '12.0000')->assertJsonPath('data.cfop.code', '6152')
            ->assertJsonPath('data.pis_cofins.cst', '49')->assertJsonPath('data.difal', null);
        $this->simulate('transfer', ['destination_branch_id' => $goBranch->id])->assertOk()
            ->assertJsonPath('data.icms.code', '41')->assertJsonPath('data.cfop.code', '5152');
    }

    public function test_produto_de_fabricacao_propria_usa_cfop_x101(): void
    {
        $this->regime('presumido');
        $this->pao->forceFill(['sped_item_type' => '04'])->save();

        $this->simulate('sale', ['person_id' => $this->contributorGo->id])->assertOk()->assertJsonPath('data.cfop.code', '5101');
    }

    public function test_devolucao_de_venda_entra_com_cfop_1202_e_credito_no_lucro_real(): void
    {
        $this->regime('real', ['irpj_period' => 'quarterly']);

        $this->simulate('sale_return', ['person_id' => $this->contributorGo->id])->assertOk()
            ->assertJsonPath('data.cfop.code', '1202')->assertJsonPath('data.pis_cofins.cst', '50')->assertJsonPath('data.ibs_cbs', null);
    }

    public function test_regra_da_empresa_vence_a_da_plataforma_e_a_mais_especifica_vence(): void
    {
        $this->regime('presumido');
        $this->companyRule('icms', ['name' => 'Geral da empresa', 'result' => ['cst' => '20', 'rate' => 'auto', 'base_reduction_pct' => '10']]);
        $this->companyRule('icms', ['name' => 'Padaria', 'ncm_prefix' => '1905', 'result' => ['cst' => '20', 'rate' => 'auto', 'base_reduction_pct' => '30']]);
        $this->companyRule('icms', ['name' => 'Só o pão', 'product_id' => $this->pao->id, 'result' => ['cst' => '20', 'rate' => 'auto', 'base_reduction_pct' => '50']]);

        $this->simulate('sale', ['person_id' => $this->contributorGo->id])->assertOk()
            ->assertJsonPath('data.icms.rule.name', 'Só o pão')->assertJsonPath('data.icms.rule.candidates', 4)->assertJsonPath('data.icms.base_reduction_pct', '50');
        $this->simulate('sale', ['person_id' => $this->contributorGo->id, 'product_id' => $this->bolo->id])->assertOk()
            ->assertJsonPath('data.icms.rule.name', 'Geral da empresa');
    }

    public function test_empate_de_especificidade_e_erro_de_configuracao(): void
    {
        $this->regime('presumido');
        $this->companyRule('icms', ['name' => 'Benefício A', 'ncm_prefix' => '1905', 'result' => ['cst' => '20', 'rate' => 'auto']]);
        $this->companyRule('icms', ['name' => 'Benefício B', 'ncm_prefix' => '1905', 'result' => ['cst' => '40', 'rate' => '0']]);

        $this->simulate('sale', ['person_id' => $this->contributorGo->id])->assertOk()
            ->assertJsonPath('data.icms', null)
            ->assertJsonPath('data.errors.0', 'Conflito nas regras de ICMS: "Benefício A", "Benefício B" têm a mesma especificidade. Torne uma delas mais específica ou encerre a vigência de outra.');
    }

    public function test_regra_fora_da_vigencia_ou_inativa_nao_vale(): void
    {
        $this->regime('presumido', ['valid_from' => '2025-01-01']);
        $this->companyRule('icms', ['name' => 'Benefício encerrado', 'valid_until' => '2025-12-31', 'result' => ['cst' => '40', 'rate' => '0']]);
        $this->companyRule('icms', ['name' => 'Desligada', 'active' => false, 'result' => ['cst' => '40', 'rate' => '0']]);

        $this->simulate('sale', ['person_id' => $this->contributorGo->id])->assertOk()->assertJsonPath('data.icms.rule.source', 'platform');
        $this->simulate('sale', ['person_id' => $this->contributorGo->id, 'date' => '2025-06-01'])->assertOk()->assertJsonPath('data.icms.rule.name', 'Benefício encerrado');
    }

    public function test_uf_sem_regras_e_cadastro_incompleto_sao_explicados(): void
    {
        $this->simulate('sale', ['person_id' => $this->contributorGo->id])
            ->assertStatus(422)->assertJsonValidationErrors(['regime' => 'Defina o regime tributário da empresa vigente em 28/11/2026.'], 'error.details');

        $this->regime('presumido');
        $this->branch->forceFill(['uf' => 'SP'])->save();
        $this->simulate('sale', ['person_id' => $this->contributorGo->id])->assertOk()
            ->assertJsonPath('data.errors.0', 'Nenhuma regra de ICMS para "Venda de mercadoria" de SP para GO (presumido) em 28/11/2026.');

        $this->simulate('sale', ['person_id' => $this->contributorGo->id, 'product_id' => Product::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'service', 'unit_id' => $this->bolo->unit_id])->id])
            ->assertStatus(422)->assertJsonValidationErrors(['product_id'], 'error.details');
    }
}
