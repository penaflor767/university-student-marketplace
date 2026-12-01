<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\RegisterController;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:login');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'user']);

    Route::middleware('role:buyer')->get('/buyer/access', fn (): JsonResponse => response()->json([
        'message' => 'Authorized for buyer area.',
        'area' => 'buyer',
    ]));

    Route::middleware('role:seller')->get('/seller/access', fn (): JsonResponse => response()->json([
        'message' => 'Authorized for seller area.',
        'area' => 'seller',
    ]));

    Route::middleware('role:admin')->get('/admin/access', fn (): JsonResponse => response()->json([
        'message' => 'Authorized for admin area.',
        'area' => 'admin',
    ]));
});

Route::post('/register', [RegisterController::class, 'store'])
    ->middleware('throttle:6,1');
