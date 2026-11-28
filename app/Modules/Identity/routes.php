<?php

use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\DeviceController;
use App\Modules\Identity\Http\Controllers\EmailVerificationController;
use App\Modules\Identity\Http\Controllers\MeController;
use App\Modules\Identity\Http\Controllers\MfaController;
use App\Modules\Identity\Http\Controllers\NotificationController;
use App\Modules\Identity\Http\Controllers\PasswordController;
use App\Modules\Identity\Http\Controllers\SessionController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    // Públicas (com limite por IP; o limite por e-mail+IP fica no LoginService)
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:30,1');
    Route::post('token', [AuthController::class, 'token'])->middleware('throttle:30,1');
    Route::post('forgot-password', [PasswordController::class, 'forgot'])->middleware('throttle:5,1');
    Route::post('reset-password', [PasswordController::class, 'reset'])->middleware('throttle:5,1');
    Route::get('email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
        ->middleware(['signed', 'throttle:10,1'])
        ->name('verification.verify');

    // Autenticadas
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('email/resend', [EmailVerificationController::class, 'resend'])->middleware('throttle:6,1');

        Route::post('mfa/setup', [MfaController::class, 'setup']);
        Route::post('mfa/confirm', [MfaController::class, 'confirm'])->middleware('throttle:10,1');
        Route::post('mfa/disable', [MfaController::class, 'disable'])->middleware('throttle:10,1');

        Route::get('devices', [DeviceController::class, 'index']);
        Route::delete('devices', [DeviceController::class, 'destroyOthers']);
        Route::delete('devices/{id}', [DeviceController::class, 'destroy'])->whereNumber('id');

        Route::get('sessions', [SessionController::class, 'index']);
        Route::delete('sessions', [SessionController::class, 'destroyOthers']);
        Route::delete('sessions/{ref}', [SessionController::class, 'destroy'])->where('ref', '[a-f0-9]{32}');
    });
});

Route::middleware('auth:sanctum')->prefix('me')->group(function () {
    Route::get('/', [MeController::class, 'show']);
    Route::patch('profile', [MeController::class, 'updateProfile']);
    Route::put('password', [PasswordController::class, 'change']);

    Route::get('notifications', [NotificationController::class, 'index']);
    Route::post('notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('notifications/{id}/read', [NotificationController::class, 'markRead']);
});
