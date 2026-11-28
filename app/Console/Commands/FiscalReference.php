<?php

namespace App\Console\Commands;

use App\Modules\Fiscal\Services\PlatformRulesSeeder;
use App\Modules\Fiscal\Services\ReferenceImporter;
use App\Modules\Fiscal\Services\ReferenceSeeder;
use Illuminate\Console\Command;
use Throwable;

/** Carrega/atualiza as tabelas fiscais de referência da plataforma. */
class FiscalReference extends Command
{
    protected $signature = 'erp:fiscal:reference
        {dataset=all : seed | ncm | municipalities | cest | class-trib | all (seed + ncm + municipalities)}
        {--file= : arquivo local (obrigatório para cest e class-trib; opcional para ncm/municipalities)}';

    protected $description = 'Importa as tabelas fiscais oficiais (NCM, municípios IBGE, CEST, cClassTrib) e semeia CST/CFOP/alíquotas de ICMS e as regras-base';

    public function handle(ReferenceSeeder $seeder, ReferenceImporter $importer, PlatformRulesSeeder $rules): int
    {
        $file = $this->option('file') ?: null;
        $dataset = $this->argument('dataset');

        try {
            if (in_array($dataset, ['seed', 'all'], true)) {
                $counts = $seeder->run();
                $this->info("Referência semeada: {$counts['csts']} CST/CSOSN, {$counts['cfops']} CFOP, {$counts['icms_rates']} alíquotas de ICMS verificadas.");
                $created = $rules->run();
                $this->info("Regras-base (GO/DF): {$created['operations']} naturezas de operação e {$created['rules']} regras novas (existentes não são alteradas).");
            }
            if (in_array($dataset, ['ncm', 'all'], true)) {
                $this->info('NCM importados: '.$importer->ncm($dataset === 'ncm' ? $file : null));
            }
            if (in_array($dataset, ['municipalities', 'all'], true)) {
                $this->info('Municípios importados: '.$importer->municipalities($dataset === 'municipalities' ? $file : null));
            }
            if ($dataset === 'cest') {
                $this->info('CEST importados: '.$importer->cest($file ?? throw new \RuntimeException('Informe --file com o CSV do CEST.')));
            }
            if ($dataset === 'class-trib') {
                $this->info('cClassTrib importados: '.$importer->classTrib($file ?? throw new \RuntimeException('Informe --file com o CSV da tabela cClassTrib.')));
            }
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
