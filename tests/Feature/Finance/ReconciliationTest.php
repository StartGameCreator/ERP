<?php

namespace Tests\Feature\Finance;

use App\Modules\Finance\Models\Settlement;
use App\Modules\Finance\Models\StatementLine;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

class ReconciliationTest extends FinanceTestCase
{
    /** Extrato OFX 1.x (SGML, sem fechamento de tags), como o de bancos brasileiros. */
    private function ofx(array $lines): string
    {
        $tx = '';
        foreach ($lines as [$fitid, $date, $amount, $memo]) {
            $tx .= "<STMTTRN>\n<TRNTYPE>OTHER\n<DTPOSTED>{$date}120000[-3:BRT]\n<TRNAMT>{$amount}\n<FITID>{$fitid}\n<MEMO>{$memo}\n</STMTTRN>\n";
        }

        return "OFXHEADER:100\nDATA:OFXSGML\nCHARSET:1252\n\n<OFX>\n<BANKMSGSRSV1><STMTTRNRS><STMTRS>\n<BANKTRANLIST>\n<DTSTART>20261101\n<DTEND>20261130\n{$tx}</BANKTRANLIST>\n</STMTRS></STMTTRNRS></BANKMSGSRSV1>\n</OFX>\n";
    }

    private function upload(string $content): TestResponse
    {
        return $this->post('/api/v1/finance/statement-imports', [
            'account_id' => $this->bank->id, 'file' => UploadedFile::fake()->createWithContent('extrato.ofx', $content),
        ], ['Accept' => 'application/json']);
    }

    public function test_importa_extrato_e_concilia_sozinho_quando_ha_um_unico_lancamento_compativel(): void
    {
        $this->settle($this->title(['amount_cents' => 15000]), ['principal_cents' => 15000, 'paid_at' => now()->toDateString()]);
        $d = now()->format('Ymd');

        $this->upload($this->ofx([['A1', $d, '150.00', 'PIX RECEBIDO'], ['A2', $d, '-12,90', 'TARIFA PACOTE']]))
            ->assertCreated()->assertJsonPath('data.imported', 2)->assertJsonPath('data.matched', 1);

        $this->getJson("/api/v1/finance/statement-lines?account_id={$this->bank->id}&status=matched")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.amount_cents', 15000)->assertJsonPath('data.0.entry.reconciled', true);
    }

    public function test_reimportar_o_mesmo_extrato_nao_duplica(): void
    {
        $file = $this->ofx([['B1', now()->format('Ymd'), '-50.00', 'BOLETO']]);
        $this->upload($file)->assertCreated();

        $this->upload($file)->assertCreated()->assertJsonPath('data.imported', 0)->assertJsonPath('data.duplicates', 1);
    }

    public function test_lanca_a_tarifa_a_partir_da_linha_do_extrato(): void
    {
        $this->upload($this->ofx([['C1', now()->format('Ymd'), '-12.90', 'TARIFA']]));
        $line = StatementLine::withoutGlobalScopes()->sole();

        $this->postJson("/api/v1/finance/statement-lines/{$line->id}/entry", ['category_id' => $this->category('bank_fees'), 'description' => 'Tarifa bancária'])
            ->assertCreated()->assertJsonPath('data.status', 'matched');

        $this->assertSame(-1290, $this->balance($this->bank));
    }

    public function test_pareamento_manual_exige_mesmo_valor_e_sentido(): void
    {
        $settled = $this->settle($this->title(['amount_cents' => 9900]), ['principal_cents' => 9900])->json('data.settlement_id');
        $this->upload($this->ofx([['D1', now()->subDays(10)->format('Ymd'), '99.00', 'DEPOSITO']])); // fora da tolerância de data: não casa sozinho
        $line = StatementLine::withoutGlobalScopes()->sole();
        $entry = Settlement::withoutGlobalScopes()->find($settled)->entry_id;

        $this->postJson("/api/v1/finance/statement-lines/{$line->id}/match", ['entry_id' => $entry])->assertOk()->assertJsonPath('data.status', 'matched');
        $this->postJson("/api/v1/finance/statement-lines/{$line->id}/unmatch")->assertOk()->assertJsonPath('data.status', 'unmatched');

        $other = $this->postJson("/api/v1/finance/accounts/{$this->bank->id}/entries", ['direction' => 'in', 'amount_cents' => 5000, 'entry_date' => now()->toDateString(), 'category_id' => $this->category('other_income'), 'description' => 'X'])->json('data.id');
        $this->postJson("/api/v1/finance/statement-lines/{$line->id}/match", ['entry_id' => $other])->assertStatus(422);
    }

    public function test_arquivo_que_nao_e_ofx_e_recusado(): void
    {
        $this->upload("data;valor\n2026-11-01;10,00\n")->assertStatus(422)->assertJsonValidationErrors(['file' => 'Arquivo não parece ser um extrato OFX.'], 'error.details');
    }
}
