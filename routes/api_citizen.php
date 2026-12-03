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

\Illuminate\Support\Facades\Route::middleware([
    'auth:sanctum',
    \App\Http\Middleware\EnsureCitizen::class,
    'throttle:60,1,citizen-zones',
])->group(function () {
    \Illuminate\Support\Facades\Route::get(
        '/zonas',
        [\App\Http\Controllers\Api\Citizen\CitizenZoneController::class, 'index']
    )->name('citizen.zones.index');

    \Illuminate\Support\Facades\Route::get(
        '/zona',
        [\App\Http\Controllers\Api\Citizen\CitizenZoneController::class, 'current']
    )->name('citizen.zones.current');

    \Illuminate\Support\Facades\Route::post(
        '/zonas/detectar',
        [\App\Http\Controllers\Api\Citizen\CitizenZoneController::class, 'detect']
    )->name('citizen.zones.detect');
});

\Illuminate\Support\Facades\Route::post(
    '/zonas/confirmar',
    [\App\Http\Controllers\Api\Citizen\CitizenZoneController::class, 'confirm']
)->middleware([
    'auth:sanctum',
    \App\Http\Middleware\EnsureCitizen::class,
    'throttle:10,1,citizen-zone-confirm',
])->name('citizen.zones.confirm');
\Illuminate\Support\Facades\Route::post(
    '/zonas/asignar-manual',
    [\App\Http\Controllers\Api\Citizen\CitizenZoneController::class, 'assignManually']
)->middleware([
    'auth:sanctum',
    \App\Http\Middleware\EnsureCitizen::class,
    'throttle:10,1,citizen-zone-confirm',
])->name('citizen.zones.assign-manual');

\Illuminate\Support\Facades\Route::middleware([
    'auth:sanctum',
    \App\Http\Middleware\EnsureCitizen::class,
    'throttle:60,1,citizen-programmings',
])->group(function () {
    \Illuminate\Support\Facades\Route::get(
        '/programaciones',
        [\App\Http\Controllers\Api\Citizen\CitizenProgrammingController::class, 'index']
    )->name('citizen.programmings.index');

    \Illuminate\Support\Facades\Route::get(
        '/programaciones/hoy',
        [\App\Http\Controllers\Api\Citizen\CitizenProgrammingController::class, 'today']
    )->name('citizen.programmings.today');
});

\Illuminate\Support\Facades\Route::get(
    '/programaciones/{programming}',
    [\App\Http\Controllers\Api\Citizen\CitizenProgrammingController::class, 'show']
)->whereNumber('programming')->middleware([
    'auth:sanctum',
    \App\Http\Middleware\EnsureCitizen::class,
    'throttle:60,1,citizen-programmings',
])->name('citizen.programmings.show');

\Illuminate\Support\Facades\Route::get(
    '/programaciones/{programming}/seguimiento',
    [\App\Http\Controllers\Api\Citizen\CitizenTrackingController::class, 'show']
)->whereNumber('programming')->middleware([
    'auth:sanctum',
    \App\Http\Middleware\EnsureCitizen::class,
    'throttle:10,1,citizen-tracking',
])->name('citizen.tracking.show');

\Illuminate\Support\Facades\Route::get(
    '/programaciones/{programming}/calificacion',
    [\App\Http\Controllers\Api\Citizen\CitizenRatingController::class, 'show']
)->whereNumber('programming')->middleware([
    'auth:sanctum',
    \App\Http\Middleware\EnsureCitizen::class,
    'throttle:60,1,citizen-rating-read',
])->name('citizen.ratings.show');

\Illuminate\Support\Facades\Route::post(
    '/programaciones/{programming}/calificacion',
    [\App\Http\Controllers\Api\Citizen\CitizenRatingController::class, 'store']
)->whereNumber('programming')->middleware([
    'auth:sanctum',
    \App\Http\Middleware\EnsureCitizen::class,
    'throttle:10,1,citizen-rating-write',
])->name('citizen.ratings.store');

\Illuminate\Support\Facades\Route::get(
    '/historial',
    [\App\Http\Controllers\Api\Citizen\CitizenHistoryController::class, 'index']
)->middleware([
    'auth:sanctum',
    \App\Http\Middleware\EnsureCitizen::class,
    'throttle:60,1,citizen-history',
])->name('citizen.history.index');

\Illuminate\Support\Facades\Route::get(
    '/historial/{programming}',
    [\App\Http\Controllers\Api\Citizen\CitizenHistoryController::class, 'show']
)->whereNumber('programming')->middleware([
    'auth:sanctum',
    \App\Http\Middleware\EnsureCitizen::class,
    'throttle:60,1,citizen-history',
])->name('citizen.history.show');
