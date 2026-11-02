<?php

use App\Http\Controllers\Api\AdvisorPerformanceController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\InteractionController;
use App\Http\Controllers\Api\PaymentPromiseController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — ESCALL Control
|--------------------------------------------------------------------------
|
| Todas las rutas API retornan respuestas JSON consistentes y están
| protegidas con Laravel Sanctum mediante tokens Bearer para la SPA.
|
*/

// Rutas públicas de autenticación
Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login']);
});

// Rutas protegidas mediante autenticación Sanctum
Route::middleware('auth:sanctum')->group(function () {
    // Sesión y perfil de usuario
    Route::prefix('auth')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
    });

    // Catálogos para filtros y formularios
    Route::prefix('catalogs')->group(function () {
        Route::get('/carteras', [CatalogController::class, 'carteras']);
        Route::get('/asesores', [CatalogController::class, 'asesores']);
        Route::get('/tipificaciones', [CatalogController::class, 'tipificaciones']);
    });

    // Clientes y Ficha 360° (con aislamiento por rol)
    Route::get('/clients', [ClientController::class, 'index']);
    Route::get('/clients/{id}', [ClientController::class, 'show']);

    // Gestiones operativas (alimentadas del CRM y homologadas)
    Route::get('/interactions', [InteractionController::class, 'index']);

    // Dashboard KPIs y evolución
    Route::get('/dashboard/kpis', [DashboardController::class, 'kpis']);

    // Rendimiento de asesores
    Route::get('/advisors/performance', [AdvisorPerformanceController::class, 'index']);

    // Promesas de pago (derivadas de tipificación 4)
    Route::get('/promises', [PaymentPromiseController::class, 'index']);
});
