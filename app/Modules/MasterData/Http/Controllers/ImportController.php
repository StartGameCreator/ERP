<?php

namespace App\Modules\MasterData\Http\Controllers;

use App\Modules\MasterData\Services\CsvImport;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Importação de pessoas e produtos por CSV: modelo, prévia (sem gravar) e gravação. */
class ImportController
{
    public function __construct(private CsvImport $import) {}

    public function template(string $entity): Response
    {
        return response($this->import->template($entity), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="modelo-'.($entity === 'people' ? 'pessoas' : 'produtos').'.csv"',
        ]);
    }

    public function run(Request $request, string $entity): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:2048', 'mimetypes:text/plain,text/csv,application/csv,application/vnd.ms-excel'],
            'commit' => ['boolean'],
        ]);
        $commit = (bool) ($data['commit'] ?? false);

        $result = $this->import->run($entity, $request->file('file'), $commit);
        if ($commit && $result['errors'] !== []) {
            return ApiResponse::error('IMPORT_INVALID', 'O arquivo tem erros; nada foi importado.', 422, $result);
        }

        return ApiResponse::success($result);
    }
}
