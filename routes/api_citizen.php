<?php

use App\Http\Controllers\Api\Citizen\CitizenAuthController;
use App\Http\Middleware\EnsureCitizen;
use Illuminate\Support\Facades\Route;

// Rutas publicas.
Route::post('/register', [CitizenAuthController::class, 'register'])
    ->middleware('throttle:5,1')
    ->name('citizen.register');

Route::post('/login', [CitizenAuthController::class, 'login'])
    ->middleware('throttle:5,1,citizen-login')
    ->name('citizen.login');

// Rutas protegidas.
Route::middleware([
    'auth:sanctum',
    EnsureCitizen::class,
])->group(function () {

    Route::get('/perfil', [CitizenAuthController::class, 'profile'])
        ->name('citizen.profile');

    Route::post('/logout', [CitizenAuthController::class, 'logout'])
        ->name('citizen.logout');

});