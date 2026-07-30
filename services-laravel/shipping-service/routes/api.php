<?php

use App\Http\Controllers\ShippingController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [ShippingController::class, 'health']);
Route::post('/shipments', [ShippingController::class, 'store']);
Route::post('/shipments/{orderId}/cancel', [ShippingController::class, 'cancel']);
