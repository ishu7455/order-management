<?php

use App\Http\Controllers\PaymentController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [PaymentController::class, 'health']);
Route::post('/payments', [PaymentController::class, 'store']);
Route::post('/payments/{orderId}/refund', [PaymentController::class, 'refund']);
