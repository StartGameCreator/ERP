<?php

namespace App\Modules\MasterData\Http\Controllers;

use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Services\PrivacyService;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** LGPD: relatório dos dados do titular e anonimização. */
class PrivacyController
{
    public function __construct(private PrivacyService $privacy) {}

    public function export(Request $request, string $id): JsonResponse
    {
        return ApiResponse::success($this->privacy->export(Person::query()->findOrFail($id), $request->user()));
    }

    public function anonymize(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255'], 'confirm' => ['required', 'accepted']],
            ['confirm.accepted' => 'Confirme: a anonimização não pode ser desfeita.']);
        $person = $this->privacy->anonymize(Person::query()->findOrFail($id), $data['reason']);

        return ApiResponse::success($person->only(['id', 'name', 'active']));
    }
}
