<?php

use App\Http\Controllers\Api\PaymentController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->file(public_path('index.html')));
Route::get('/models', fn () => response()->file(public_path('models/index.html')));
Route::get('/models/', fn () => response()->file(public_path('models/index.html')));

Route::get('/pay/checkout/{orderNo}', [PaymentController::class, 'checkout']);
Route::get('/pay/return', [PaymentController::class, 'returnPage']);

Route::get('/console/', fn () => response()->file(public_path('console/index.html')));

Route::get('/console/{any?}', function () {
    return response()->file(public_path('console/index.html'));
})->where('any', '.*');

Route::get('/admin/', fn () => redirect('/_admin/', 301));

Route::get('/admin/{any?}', function () {
    return redirect('/_admin/', 301);
})->where('any', '.*');

Route::get('/_admin/', fn () => response()->file(public_path('_admin/index.html')));

Route::get('/_admin/{any?}', function () {
    return response()->file(public_path('_admin/index.html'));
})->where('any', '.*');
