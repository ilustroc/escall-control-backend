<?php

use App\Http\Controllers\Api\AdminParameterController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AdvisorPerformanceController;
use App\Http\Controllers\Api\AlertController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\InteractionController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PaymentPromiseController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SyncController;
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
    Route::post('/login', [AuthController::class, 'login'])->name('login');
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

    // Pagos y conciliación bancaria
    Route::get('/payments', [PaymentController::class, 'index']);
    Route::get('/payments/{id}', [PaymentController::class, 'show']);
    Route::post('/payments/reconcile', [PaymentController::class, 'reconcile']);

    // Importaciones masivas y staging
    Route::prefix('imports')->group(function () {
        Route::get('/', [ImportController::class, 'index']);
        Route::get('/template/{type}', [ImportController::class, 'downloadTemplate']);
        Route::post('/assignments', [ImportController::class, 'importAssignments']);
        Route::post('/payments', [ImportController::class, 'importPayments']);
        Route::get('/{id}', [ImportController::class, 'show']);
        Route::get('/{id}/observations', [ImportController::class, 'observations']);
        Route::get('/{id}/observations/export', [ImportController::class, 'exportObservations']);
    });

    // Sincronización automática SP Gestiones (Centro de Control)
    Route::prefix('sync')->group(function () {
        Route::get('/status', [SyncController::class, 'status']);
        Route::get('/runs', [SyncController::class, 'runs']);
        Route::post('/retry', [SyncController::class, 'retry']);
    });

    // Alertas operativas
    Route::get('/alerts', [AlertController::class, 'index']);
    Route::post('/alerts/{id}/ack', [AlertController::class, 'acknowledge']);

    // Reportes ejecutivos y exportaciones
    Route::prefix('reports')->group(function () {
        Route::get('/preview', [ReportController::class, 'preview']);
        Route::get('/export', [ReportController::class, 'export']);
    });

    // Módulos Administrativos (Gobernanza y Parámetros)
    Route::prefix('admin')->group(function () {
        Route::get('/users', [AdminUserController::class, 'index']);
        Route::post('/users', [AdminUserController::class, 'store']);
        Route::put('/users/{id}', [AdminUserController::class, 'update']);
        Route::patch('/users/{id}/toggle-status', [AdminUserController::class, 'toggleStatus']);

        Route::get('/parameters', [AdminParameterController::class, 'index']);
        Route::put('/parameters/{id}', [AdminParameterController::class, 'update']);
    });
});
