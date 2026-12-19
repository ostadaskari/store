<?php

use App\Http\Controllers\StoreReservationController;
use App\Http\Middleware\StoreCoordinatorToken;
use Illuminate\Support\Facades\Route;

Route::post('/internal/store-orders/manual-release', [StoreReservationController::class, 'manualRelease'])
    ->middleware([StoreCoordinatorToken::class, 'throttle:10,1']);
Route::post('/internal/store-orders/resolve-paid-conflict', [StoreReservationController::class, 'resolvePaidConflict'])
    ->middleware([StoreCoordinatorToken::class, 'throttle:10,1']);
