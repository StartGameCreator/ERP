<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Fiscal\Models\FiscalDocument;
use NFePHP\DA\NFe\Danfce;
use NFePHP\DA\NFe\Danfe;

/**
 * DANFE (NF-e) e DANFCE (NFC-e) em PDF, pela biblioteca sped-da. Usa o XML autorizado (com protocolo) quando
 * existir; antes da autorização a impressão sai marcada como sem valor fiscal (homologação/sem protocolo).
 */
class DanfeRenderer
{
    public function render(FiscalDocument $document): string
    {
        $xml = $document->authorized_xml ?? $document->xml;
        $da = $document->model === 65 ? new Danfce($xml) : new Danfe($xml);
        $da->debugMode(false);
        $da->creditsIntegratorFooter('ERP White Label');

        return $da->render();
    }
}
