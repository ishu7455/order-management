<?php

use App\Http\Controllers\CoordinatorController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [CoordinatorController::class, 'health']);
Route::post('/admin/bulk-load', [CoordinatorController::class, 'bulkLoad']);
Route::get('/orders', [CoordinatorController::class, 'index']);
Route::get('/orders/{id}', [CoordinatorController::class, 'show']);
Route::post('/orders/{id}/retry-undo', [CoordinatorController::class, 'retryUndo']);
Route::post('/orders/{id}/ship', [CoordinatorController::class, 'ship']);
Route::get('/internal/shipped-orders', [CoordinatorController::class, 'shippedOrders']);
