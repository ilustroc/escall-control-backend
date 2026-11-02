<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Models\PaymentReconciliation;
use App\Models\SystemParameter;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PaymentPromiseService
{
    /**
     * Evalúa y actualiza los estados dinámicos de las promesas de pago
     * (vigente, vence_hoy, vencida) para compromisos no cumplidos ni anulados.
     */
    public function updateDynamicStatuses(): int
    {
        $today = Carbon::now('America/Lima')->toDateString();
        $toleranceDays = (int) (SystemParameter::where('key', 'pdp.auto_reconcile_tolerance_days')->value('value') ?? 2);
        $expiredThreshold = Carbon::now('America/Lima')->subDays($toleranceDays)->toDateString();

        $updatedCount = 0;

        // 1. Promesas que vencen exactamente hoy
        $venceHoy = PaymentPromise::whereNotIn('status', [PaymentPromise::STATUS_CUMPLIDA, PaymentPromise::STATUS_ANULADA])
            ->whereDate('promise_date', $today)
            ->where('status', '!=', PaymentPromise::STATUS_VENCE_HOY)
            ->update(['status' => PaymentPromise::STATUS_VENCE_HOY]);

        $updatedCount += $venceHoy;

        // 2. Promesas futuras vigentes
        $vigentes = PaymentPromise::whereNotIn('status', [PaymentPromise::STATUS_CUMPLIDA, PaymentPromise::STATUS_ANULADA])
            ->whereDate('promise_date', '>', $today)
            ->where('status', '!=', PaymentPromise::STATUS_PENDIENTE)
            ->update(['status' => PaymentPromise::STATUS_PENDIENTE]); // 'vigente' / 'pendiente'

        $updatedCount += $vigentes;

        // 3. Promesas vencidas (fecha anterior a hoy tras tolerancia)
        $vencidas = PaymentPromise::whereNotIn('status', [PaymentPromise::STATUS_CUMPLIDA, PaymentPromise::STATUS_ANULADA])
            ->whereDate('promise_date', '<', $today)
            ->where('status', '!=', PaymentPromise::STATUS_VENCIDA)
            ->update(['status' => PaymentPromise::STATUS_VENCIDA]);

        $updatedCount += $vencidas;

        return $updatedCount;
    }

    /**
     * Concilia automáticamente pagos registrados con promesas pendientes del mismo cliente.
     * Criterio:
     * - Mismo client_id
     * - Fecha de pago dentro del rango [promise_date - 1 día, promise_date + tolerancia]
     * - Pago no conciliado previamente
     */
    public function autoReconcilePayments(): int
    {
        $toleranceDays = (int) (SystemParameter::where('key', 'pdp.auto_reconcile_tolerance_days')->value('value') ?? 3);

        $pendingPromises = PaymentPromise::whereNotIn('status', [PaymentPromise::STATUS_CUMPLIDA, PaymentPromise::STATUS_ANULADA])
            ->whereNotNull('client_id')
            ->get();

        $reconciledCount = 0;

        foreach ($pendingPromises as $promise) {
            $pDate = Carbon::parse($promise->promise_date);
            $minDate = $pDate->copy()->subDays(1)->toDateString();
            $maxDate = $pDate->copy()->addDays($toleranceDays)->toDateString();

            // Buscar pago coincidente no conciliado del cliente
            $payment = Payment::where('client_id', $promise->client_id)
                ->where('reconciled', false)
                ->whereBetween('payment_date', [$minDate, $maxDate])
                ->orderBy('payment_date', 'asc')
                ->first();

            if ($payment) {
                DB::transaction(function () use ($promise, $payment, &$reconciledCount) {
                    PaymentReconciliation::create([
                        'payment_id' => $payment->id,
                        'payment_promise_id' => $promise->id,
                        'reconciled_by_user_id' => null,
                        'reconciled_amount' => $payment->amount,
                        'reconciled_at' => Carbon::now('America/Lima'),
                        'notes' => 'Conciliación automática por coincidencia de titular y ventana de pago.',
                    ]);

                    $payment->update([
                        'reconciliation_status' => Payment::STATUS_MATCHED,
                        'reconciled' => true,
                    ]);

                    $status = ($payment->amount >= $promise->amount)
                        ? PaymentPromise::STATUS_CUMPLIDA
                        : PaymentPromise::STATUS_PARCIAL;

                    $promise->update([
                        'status' => $status,
                        'fulfilled_at' => Carbon::now('America/Lima'),
                        'fulfilled_amount' => $payment->amount,
                    ]);

                    $reconciledCount++;
                });
            }
        }

        return $reconciledCount;
    }
}
