<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\ListingController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\RegisterController;
use App\Http\Controllers\Api\SellerController;
use App\Http\Controllers\Api\XenditWebhookController;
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

Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/listings', [ListingController::class, 'index']);
Route::post('/webhooks/xendit', XenditWebhookController::class)
    ->middleware('throttle:60,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/seller/activate', [SellerController::class, 'activate'])
        ->middleware('role:buyer,seller');
    Route::middleware('role:seller')->group(function () {
        Route::get('/seller/listings', [SellerController::class, 'listings']);
        Route::post('/seller/listings', [SellerController::class, 'createListing']);
        Route::delete('/seller/listings/{listing}', [SellerController::class, 'deactivateListing'])->whereNumber('listing');
    });

    Route::middleware('role:buyer')->group(function () {
        Route::get('/cart', [CartController::class, 'show']);
        Route::post('/cart/items', [CartController::class, 'add']);
        Route::patch('/cart/items/{listing}', [CartController::class, 'update'])->whereNumber('listing');
        Route::delete('/cart/items/{listing}', [CartController::class, 'remove'])->whereNumber('listing');
        Route::get('/orders', [OrderController::class, 'index']);
        Route::post('/orders', [OrderController::class, 'store'])->middleware('throttle:10,1');
        Route::get('/orders/{orderNumber}', [OrderController::class, 'show']);
        Route::post('/orders/{orderNumber}/cancel', [OrderController::class, 'cancel'])
            ->middleware('throttle:10,1');
        Route::post('/orders/{orderNumber}/sync', [OrderController::class, 'synchronize'])
            ->middleware('throttle:10,1');
    });
});
