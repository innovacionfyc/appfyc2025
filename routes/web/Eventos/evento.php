<?php


use App\Http\Controllers\Evento\EventoController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'rol:super-admin,admin'])->prefix('admin')->group(function () {
    Route::get('/eventos/data', [EventoController::class, 'show'])->name('eventos.dashboard');
    Route::get('/eventos/data/archivados', [EventoController::class, 'archivados'])->name('eventos.archivados');

    Route::get('/eventos/calendario', [EventoController::class, 'calendario'])->name('eventos.calendario');

    Route::post('/eventos/crear', [EventoController::class, 'store'])->name('eventos.store');
    Route::put('/eventos/{evento}/update', [EventoController::class, 'update'])->name('eventos.update');
    Route::post('/eventos/revisar-fechas', [EventoController::class, 'revisarFechas'])->name('eventos.revisar-fechas');
    Route::patch('/eventos/{evento}/archivar', [EventoController::class, 'archivar'])->name('eventos.archivar');
    Route::patch('/eventos/{evento}/desarchivar', [EventoController::class, 'desarchivar'])->name('eventos.desarchivar');
    // Eliminar retira la ficha pública: se reserva al super-admin. Para sacar de circulación está «Archivar».
    Route::delete('/eventos/{evento}', [EventoController::class, 'destroy'])->middleware('rol:super-admin')->name('eventos.destroy');
    // Eliminados y su recuperación: solo el super-admin, igual que eliminar.
    Route::middleware('rol:super-admin')->group(function () {
        Route::get('/eventos/data/papelera', [EventoController::class, 'papelera'])->name('eventos.papelera');
        Route::post('/eventos/{id}/restore', [EventoController::class, 'restore'])->name('eventos.restore');
    });
});