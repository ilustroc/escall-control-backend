<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\BrevoMailService;
use App\Services\DatabaseGuard;
use App\Services\ILovePdfService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthController extends Controller
{
    public function __invoke(ILovePdfService $iLovePdf, BrevoMailService $brevo): JsonResponse
    {
        $dbStatus = 'disconnected';
        $guardOk = false;

        try {
            DB::connection()->getPdo();
            DatabaseGuard::assertSafeDatabase();
            $dbStatus = 'connected';
            $guardOk = true;
        } catch (Throwable) {
            $dbStatus = 'error';
        }

        return response()->json([
            'status' => $dbStatus === 'connected' ? 'ok' : 'degraded',
            'database' => $dbStatus,
            'databaseGuard' => $guardOk,
            'phpwordAvailable' => class_exists(\PhpOffice\PhpWord\PhpWord::class),
            'ilovepdfConfigured' => $iLovePdf->isConfigured(),
            'brevoConfigured' => $brevo->isConfigured(),
            'dataSource' => (string) config('escall.data_source', 'local'),
            'syncSchedulerEnabled' => (bool) config('escall.sync_scheduler_enabled', false),
            'allowManualInteractions' => (bool) config('escall.allow_manual_interactions', false),
            'timestamp' => now('America/Lima')->toIso8601String(),
        ]);
    }
}
