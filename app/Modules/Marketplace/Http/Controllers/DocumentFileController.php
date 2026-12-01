<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Fiscal\Http\Controllers\FiscalDocumentController;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * PDF (DANFE) e XML da nota por link assinado e temporário (1 h), gerado pela API de integração.
 * O marketplace baixa sem token; a assinatura amarra empresa, nota e formato.
 */
class DocumentFileController
{
    public function __invoke(string $tenant, string $id, string $format, TenantContext $context): Response
    {
        $context->enterPublicTenant($tenant);
        $controller = App::make(FiscalDocumentController::class);

        return $format === 'xml' ? $controller->xml($id) : App::call([$controller, 'danfe'], ['id' => $id]);
    }
}
