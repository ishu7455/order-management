<?php

use App\Http\Controllers\InventoryController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [InventoryController::class, 'health']);
Route::post('/stock/seed', [InventoryController::class, 'seed']);
Route::post('/reservations', [InventoryController::class, 'reserve']);
Route::post('/reservations/{orderId}/release', [InventoryController::class, 'release']);
