<?php

use App\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [OrderController::class, 'health']);
Route::post('/orders', [OrderController::class, 'store']);
Route::post('/orders/{orderId}/cancel', [OrderController::class, 'cancel']);
Route::get('/orders/{orderId}', [OrderController::class, 'show']);
