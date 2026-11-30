<?php

use App\Modules\Marketing\Http\Controllers\SiteController;
use Illuminate\Support\Facades\Route;

// O que buscadores e verificadores leem sem JavaScript (ADR 0031). Em produção o nginx encaminha estes caminhos
// ao Laravel; o resto da SPA é servido estático (infrastructure/docker/production/nginx.conf).
Route::get('/', [SiteController::class, 'home']);
Route::get('robots.txt', [SiteController::class, 'robots']);
Route::get('sitemap.xml', [SiteController::class, 'sitemap']);
Route::get('BingSiteAuth.xml', [SiteController::class, 'bing']);
Route::get('google{code}.html', [SiteController::class, 'googleFile'])->where('code', '[a-f0-9]{16}');
