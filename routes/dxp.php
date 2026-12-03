<?php

use App\Http\Controllers\PointsDemoController;
use App\Http\Middleware\AuthorizePointsDemo;
use App\Http\Middleware\EnsurePointsDemoAvailable;
use Illuminate\Support\Facades\Route;

Route::name('dxp.')->middleware(EnsurePointsDemoAvailable::class)->group(function () {
    Route::prefix('user/dxp')->name('user.')
        ->middleware(['auth:web', 'otp.verified', 'user.status', AuthorizePointsDemo::class.':web'])
        ->group(function () {
            Route::get('/', [PointsDemoController::class, 'member'])->name('index');
            Route::match(['get', 'post'], '/p2p', [PointsDemoController::class, 'p2p'])->name('p2p');
        });

    Route::prefix('admin/dxp')->name('operator.')
        ->middleware(['auth:admin', 'admin.otp.verified', AuthorizePointsDemo::class.':admin'])
        ->group(function () {
            Route::get('/', [PointsDemoController::class, 'operator'])->name('index');
            Route::post('/adjustments', [PointsDemoController::class, 'adjust'])->name('adjust');
        });
});
