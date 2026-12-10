<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;

// Endpoint raíz informativo del backend API (el healthcheck nativo está en GET /up)
Route::get('/', static fn (): JsonResponse => response()->json([
    'name' => config('app.name', 'IISEP API'),
    'status' => 'ok',
]))->name('home');
