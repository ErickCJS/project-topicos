<?php

use App\Http\Controllers\admin\AdminController;
use App\Http\Controllers\admin\BrandController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\EmployeeAttendanceController;

Route::get('/', function () {
    return view('welcome');
});

// Endpoint ligero para los health checks de Render; no consulta la base de datos.
Route::get('/health', function () {
    return response()->json(['status' => 'ok'], 200);
})->name('health');

// Mantiene viva la sesión web mientras el usuario trabaja en el panel.
Route::get('/session/heartbeat', function () {
    return response()->json(['authenticated' => true], 200);
})->middleware(['auth', 'active.user'])->name('session.heartbeat');

Route::get('/access-restricted', fn () => view('auth.access-restricted'))
    ->middleware('auth')
    ->name('access.restricted');

Route::prefix('employee')->name('employee.')->group(function () {
    Route::get('/login', [EmployeeAttendanceController::class, 'login'])->name('login');
    Route::post('/login', [EmployeeAttendanceController::class, 'authenticate'])->middleware('throttle:5,1')->name('authenticate');
    Route::get('/', [EmployeeAttendanceController::class, 'login'])->name('home');
});

Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
])->group(function () {
    Route::get('/dashboard', function () {
        return redirect()->route('admin.dashboard');
    })->name('dashboard');
});
