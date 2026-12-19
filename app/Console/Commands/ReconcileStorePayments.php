<?php

namespace App\Console\Commands;

use App\Jobs\SendOrderNotificationsJob;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\PaymentReconciliationLog;
use App\Models\Warehouse\StoreReservation;
use App\Services\BehpardashtOutcome;
use App\Services\StoreReservationService;
use App\Services\StoreOrderCoordinator;
use App\Services\BehpardashtGateway;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReconcileStorePayments extends Command
{
    protected $signature = 'store-orders:reconcile-payments';
    protected $description = 'Reconcile expired Mellat payment attempts and retry warehouse reservation synchronization.';

    public function handle(StoreReservationService $reservations, StoreOrderCoordinator $coordinator): int
    {
        $coordinator->retryPendingOutbox();
        $this->retryMissingReservations($reservations);

        PaymentAttempt::with('order')
            ->where(function ($query) {
                $query->whereIn('reservation_sync_state', ['pending', 'retry'])
                    ->orWhereIn('verification_state', ['pending', 'uncertain']);
            })
            ->orderBy('id')
            ->chunkById(100, function ($attempts) use ($reservations, $coordinator) {
                foreach ($attempts as $attempt) {
                    $this->reconcileOne($attempt, $reservations, $coordinator);
                }
            });

        $coordinator->retryPendingOutbox();

        return self::SUCCESS;
    }

    private function retryMissingReservations(StoreReservationService $reservations): void
    {
        Order::whereNotNull('checkout_idempotency_key')
            ->whereIn('status', ['pending', 'processing'])
            ->where('is_payment', false)
            ->where('created_at', '<=', now()->subMinutes(2))
            ->whereDoesntHave('paymentAttempts')
            ->orderBy('id')
            ->chunkById(100, function ($orders) use ($reservations): void {
                foreach ($orders as $order) {
                    $result = 'reserved';
                    $error = null;
                    try {
                        if (StoreReservation::where('external_order_id', $order->id)->exists()) continue;
                        $reservations->reserveOrder($order);
                    } catch (Throwable $exception) {
                        $result = 'retry';
                        $error = mb_substr(\App\Services\DatabaseConnectionFailure::safeMessage($exception), 0, 4000);
                        Log::warning('Checkout reservation creation will retry.', ['order_id' => $order->id, 'error' => $error]);
                    }
                    DB::table('checkout_reservation_reconciliation_logs')->insert([
                        'order_id' => $order->id,
                        'result' => $result,
                        'error' => $error,
                        'attempted_at' => now(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
    }

    private function reconcileOne(PaymentAttempt $attempt, StoreReservationService $reservations, StoreOrderCoordinator $coordinator): void
    {
        $startedAt = now();
        $retryCountBefore = (int) $attempt->reconciliation_retry_count;
        $result = 'unknown';
        $responseCode = null;
        $error = null;
        $details = [];

        try {
            $storedPayRequestCode = DB::table('payment_attempt_observations')
                ->where('payment_attempt_id', $attempt->id)->where('observation_type', 'pay_request')
                ->whereNotNull('response_code')->orderByDesc('id')->value('response_code');
            $storedCallbackCode = DB::table('payment_attempt_observations')
                ->where('payment_attempt_id', $attempt->id)->where('observation_type', 'callback')
                ->whereNotNull('response_code')->orderByDesc('id')->value('response_code');
            if ($attempt->verification_state !== 'succeeded' && $storedCallbackCode
                && BehpardashtOutcome::isDefinitiveCallbackFailure((string) $storedCallbackCode)) {
                $decision = $coordinator->decide((int) $attempt->order_id, (int) $attempt->id, 'failed', (string) $storedCallbackCode,
                    'Recovering a persisted definitive callback failure observation.', 'scheduler');
                $attempt->refresh();
                $attempt->last_reconciled_at = now(); $attempt->reconciliation_retry_count++;
                $attempt->save();
                $result = $decision['conflict'] ? 'payment_conflict' : 'callback_failure_released';
            } elseif ($attempt->verification_state !== 'succeeded' && $storedPayRequestCode
                && BehpardashtOutcome::isDefinitivePayRequestFailure((string) $storedPayRequestCode)) {
                $decision = $coordinator->decide((int) $attempt->order_id, (int) $attempt->id, 'failed', (string) $storedPayRequestCode,
                    'Recovering a persisted definitive PayRequest failure observation.', 'scheduler');
                $attempt->refresh();
                $attempt->last_reconciled_at = now(); $attempt->reconciliation_retry_count++;
                $attempt->save();
                $result = $decision['conflict'] ? 'payment_conflict' : 'pay_request_failure_released';
            } elseif ($attempt->verification_state === 'succeeded') {
                if (!$attempt->reservation_id) throw new \RuntimeException('Verified payment has no reservation reference.');
                $decision = $coordinator->decide((int) $attempt->order_id, (int) $attempt->id, 'paid', $attempt->gateway_response_code, 'Retry verified payment synchronization.', 'scheduler');
                $attempt->last_reconciled_at = now();
                $attempt->reconciliation_retry_count++;
                $attempt->save();
                $result = 'reservation_confirmed';
                if (!$decision['conflict']) $this->dispatchNotificationOnce($attempt);
            } elseif ($attempt->verification_state === 'failed' && $attempt->reservation_id) {
                $freshAttempt = PaymentAttempt::with('order')->findOrFail($attempt->id);
                if ($freshAttempt->verification_state === 'succeeded' || optional($freshAttempt->order)->is_payment) {
                    $result = 'paid_state_prevented_release';
                } else {
                    $decision = $coordinator->decide((int) $attempt->order_id, (int) $attempt->id, 'failed', $attempt->gateway_response_code,
                        'Previously recorded definitive gateway failure.', 'scheduler');
                    $attempt->last_reconciled_at = now();
                    $attempt->reconciliation_retry_count++;
                    $attempt->save();
                    $result = $decision['conflict'] ? 'payment_conflict' : 'reservation_released';
                }
            } else {
                $reservation = $attempt->reservation_id
                    ? StoreReservation::whereKey((int) $attempt->reservation_id)->first()
                    : null;

                if (!$reservation) {
                    throw new \RuntimeException('Associated warehouse reservation is unavailable.');
                }

                if ($reservation->state !== 'held' || !$reservation->payment_deadline_at || $reservation->payment_deadline_at->isFuture()) {
                    $result = 'not_due';
                } elseif (!$attempt->sale_reference_id || !$attempt->sale_order_id) {
                    // This checkout only has a verified VerifySettle call; no source-verified
                    // Mellat status inquiry is available for a callback that never supplied ids.
                    $result = 'unknown';
                    $details['reason'] = 'Gateway status query is unavailable without callback SaleReferenceId.';
                } else {
                    $responseCode = $this->retryExistingVerification($attempt);
                    $details['verify_settle_code'] = $responseCode;
                    $coordinator->recordObservation((int) $attempt->order_id, (int) $attempt->id, 'scheduled_verify', $responseCode, $details);

                    if (BehpardashtOutcome::isSuccess($responseCode)) {
                        $decision = $coordinator->decide((int) $attempt->order_id, (int) $attempt->id, 'paid', $responseCode, 'Mellat VerifySettle succeeded during reconciliation.', 'scheduler');
                        $attempt->refresh();
                        $attempt->last_reconciled_at = now();
                        $attempt->reconciliation_retry_count++;
                        $attempt->save();
                        $result = $decision['conflict'] ? 'payment_conflict' : 'payment_verified_and_reservation_confirmed';
                        if (!$decision['conflict']) $this->dispatchNotificationOnce($attempt);
                    } elseif (BehpardashtOutcome::isDefinitiveVerificationFailure($responseCode)) {
                        $decision = $coordinator->decide((int) $attempt->order_id, (int) $attempt->id, 'failed', $responseCode,
                            'Definitive Mellat VerifySettle failure during reconciliation.', 'scheduler');
                        $attempt->refresh(); $attempt->last_reconciled_at = now(); $attempt->save();
                        $result = $decision['conflict'] ? 'payment_conflict' : 'definitive_failure_released';
                    } else {
                        $result = 'unknown';
                    }
                }
            }
        } catch (Throwable $exception) {
            $result = 'retry';
            $error = mb_substr(\App\Services\DatabaseConnectionFailure::safeMessage($exception), 0, 4000);
            $attempt->last_reconciled_at = now();
            $attempt->reconciliation_retry_count++;
            $attempt->save();
            try {
                $coordinator->recordObservation((int) $attempt->order_id, (int) $attempt->id, 'scheduled_reconcile_exception', null,
                    ['error' => 'Gateway or warehouse reconciliation failed; payment state remains unresolved.']);
            } catch (Throwable $observationException) {
                Log::warning('Unable to persist reconciliation observation.', ['payment_attempt_id' => $attempt->id]);
            }
            Log::warning('Store payment reconciliation will retry.', ['payment_attempt_id' => $attempt->id, 'error' => $error]);
        }

        $attempt->last_reconciled_at = now();
        $attempt->reconciliation_retry_count = $retryCountBefore + 1;
        $attempt->save();

        PaymentReconciliationLog::create([
            'payment_attempt_id' => $attempt->id,
            'trigger' => 'scheduled',
            'result' => $result,
            'gateway_response_code' => $responseCode,
            'error' => $error,
            'safe_details' => $details,
            'attempted_at' => $startedAt,
        ]);
    }

    private function retryExistingVerification(PaymentAttempt $attempt): string
    {
        return app(BehpardashtGateway::class)->verifySettle([
            'terminalId' => config('services.behpardasht.terminal_id'),
            'userName' => config('services.behpardasht.username'),
            'userPassword' => config('services.behpardasht.password'),
            'orderId' => (int) $attempt->gateway_order_id,
            'saleOrderId' => (int) $attempt->sale_order_id,
            'saleReferenceId' => (int) $attempt->sale_reference_id,
        ]);

    }

    private function dispatchNotificationOnce(PaymentAttempt $attempt): void
    {
        $shouldDispatch = false;
        DB::transaction(function () use ($attempt, &$shouldDispatch) {
            $locked = PaymentAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if (!$locked->notification_dispatched_at) {
                $locked->notification_dispatched_at = now();
                $locked->save();
                $shouldDispatch = true;
            }
        });
        if ($shouldDispatch && $attempt->order) SendOrderNotificationsJob::dispatch($attempt->order);
    }
}
