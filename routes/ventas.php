<?php

use App\Http\Controllers\Api\VentaController;
use App\Http\Controllers\Api\VentaFileController;
use Illuminate\Support\Facades\Route;

Route::apiResource('ventas', VentaController::class);
Route::post('ventas/escriturar', [VentaController::class, 'escriturar'])->name('ventas.escriturar');
Route::post('ventas/{venta}/cancel', [VentaController::class, 'cancel'])->name('ventas.cancel');
Route::get('ventas/{venta}/pagares', [App\Http\Controllers\Api\VentaPagareController::class, 'show'])->name('ventas.pagares');
Route::patch('ventas/{venta}/cambiar-comprador', [VentaController::class, 'cambiarComprador'])->name('ventas.cambiar-comprador');
Route::get('ventas/{venta}/detalleInteresMoratorio', [VentaController::class, 'detalleInteresMoratorio']);
Route::get('ventas/{venta}/estado-de-cuenta', [VentaController::class, 'estadoDeCuenta'])->name('ventas.estado-de-cuenta');
Route::patch('ventas/{venta}/toggle-intereses', [VentaController::class, 'toggleIntereses'])->name('ventas.toggle-intereses');
Route::post('ventas/{venta}/ajustar-anticipo', [VentaController::class, 'ajustarAnticipo'])->name('ventas.ajustar-anticipo');
Route::patch('ventas/{venta}/change-moratorium-parameters', [VentaController::class, 'changeMoratoriumParameters'])->name('ventas.change-moratorium-parameters');

// Files
Route::get('ventas/{venta}/files', [VentaFileController::class, 'index'])->name('ventas.files.index');
Route::post('ventas/{venta}/files', [VentaFileController::class, 'store'])->name('ventas.files.store');
Route::delete('ventas/{venta}/files/{file}', [VentaFileController::class, 'destroy'])->name('ventas.files.destroy');


