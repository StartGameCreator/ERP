<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Support\UserPresenter;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MeController
{
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success(['user' => UserPresenter::toArray($request->user()->load('profile'))]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'locale' => ['sometimes', Rule::in(['pt_BR', 'en', 'es'])],
            'timezone' => ['sometimes', 'timezone:all'],
            'preferences' => ['sometimes', 'array'],
            'preferences.theme' => ['sometimes', Rule::in(['light', 'dark', 'system'])],
        ]);

        $user = $request->user();
        if (isset($data['name'])) {
            $user->update(['name' => $data['name']]);
        }

        $profile = $user->profile()->firstOrNew([]);
        $profile->user_id = $user->getKey();
        foreach (['phone', 'locale', 'timezone'] as $field) {
            if (array_key_exists($field, $data)) {
                $profile->{$field} = $data[$field];
            }
        }
        if (isset($data['preferences'])) {
            $profile->preferences = array_merge($profile->preferences ?? [], $data['preferences']);
        }
        $profile->save();

        return ApiResponse::success(['user' => UserPresenter::toArray($user->fresh()->load('profile'))]);
    }
}
