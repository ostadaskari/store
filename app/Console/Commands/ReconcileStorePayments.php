<?php

namespace App\Console\Commands;

use App\Jobs\SendOrderNotificationsJob;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\PaymentReconciliationLog;
use App\Models\Warehouse\StoreReservation;
use App\Services\BehpardashtOutcome;
use App\Services\StoreReservationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use SoapClient;
use Throwable;

class ReconcileStorePayments extends Command
{
    protected $signature = 'store-orders:reconcile-payments';
    protected $description = 'Reconcile expired Mellat payment attempts and retry warehouse reservation synchronization.';

    public function handle(StoreReservationService $reservations): int
    {
        $this->retryMissingReservations($reservations);

        PaymentAttempt::with('order')
            ->where(function ($query) {
                $query->whereIn('reservation_sync_state', ['pending', 'retry'])
                    ->orWhereIn('verification_state', ['pending', 'uncertain']);
            })
            ->orderBy('id')
            ->chunkById(100, function ($attempts) use ($reservations) {
                foreach ($attempts as $attempt) {
                    $this->reconcileOne($attempt, $reservations);
                }
            });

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
                        $error = mb_substr($exception->getMessage(), 0, 4000);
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

    private function reconcileOne(PaymentAttempt $attempt, StoreReservationService $reservations): void
    {
        $startedAt = now();
        $retryCountBefore = (int) $attempt->reconciliation_retry_count;
        $result = 'unknown';
        $responseCode = null;
        $error = null;
        $details = [];

        try {
            if ($attempt->verification_state === 'succeeded') {
                if (!$attempt->reservation_id) throw new \RuntimeException('Verified payment has no reservation reference.');
                $reservations->confirmPaid((int) $attempt->reservation_id, 'reservation-paid:payment-attempt:' . $attempt->id);
                $attempt->reservation_sync_state = 'confirmed';
                $attempt->last_reconciled_at = now();
                $attempt->reconciliation_retry_count++;
                $attempt->save();
                $result = 'reservation_confirmed';
                $this->dispatchNotificationOnce($attempt);
            } elseif ($attempt->verification_state === 'failed' && $attempt->reservation_id) {
                $freshAttempt = PaymentAttempt::with('order')->findOrFail($attempt->id);
                if ($freshAttempt->verification_state === 'succeeded' || optional($freshAttempt->order)->is_payment) {
                    $result = 'paid_state_prevented_release';
                } else {
                    $released = $reservations->releaseDefinitivelyFailed(
                        (int) $attempt->reservation_id,
                        'Previously recorded definitive gateway failure.',
                        'reservation-release:reconciliation:' . $attempt->id
                    );
                    $attempt->reservation_sync_state = $released ? 'released' : 'retry';
                    $attempt->last_reconciled_at = now();
                    $attempt->reconciliation_retry_count++;
                    $attempt->save();
                    $result = 'reservation_released';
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

                    if (BehpardashtOutcome::isSuccess($responseCode)) {
                        $this->persistVerifiedPayment($attempt, $responseCode);
                        $reservations->confirmPaid((int) $attempt->reservation_id, 'reservation-paid:payment-attempt:' . $attempt->id);
                        $attempt->refresh();
                        $attempt->reservation_sync_state = 'confirmed';
                        $attempt->last_reconciled_at = now();
                        $attempt->reconciliation_retry_count++;
                        $attempt->save();
                        $result = 'payment_verified_and_reservation_confirmed';
                        $this->dispatchNotificationOnce($attempt);
                    } elseif (BehpardashtOutcome::isDefinitiveVerificationFailure($responseCode)) {
                        $failureMayRelease = false;
                        DB::transaction(function () use ($attempt, $responseCode): void {
                            $order = Order::whereKey($attempt->order_id)->lockForUpdate()->firstOrFail();
                            $lockedAttempt = PaymentAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
                            if ($lockedAttempt->verification_state !== 'succeeded' && !$order->is_payment) {
                                $lockedAttempt->verification_state = 'failed';
                                $lockedAttempt->request_state = 'failed';
                                $lockedAttempt->gateway_response_code = $responseCode;
                                $lockedAttempt->reservation_sync_state = 'pending';
                                $lockedAttempt->last_reconciled_at = now();
                                $lockedAttempt->save();
                                if (!$order->is_payment) {
                                    $order->status = 'failed';
                                    $order->save();
                                }
                            }
                        });
                        $attempt->refresh();
                        $orderNow = Order::find($attempt->order_id);
                        $failureMayRelease = $attempt->verification_state === 'failed' && (!$orderNow || !$orderNow->is_payment);
                        if ($failureMayRelease) {
                            $released = $reservations->releaseDefinitivelyFailed(
                                (int) $attempt->reservation_id,
                                'Mellat verification definitively failed with code ' . $responseCode,
                                'reservation-release:gateway-reconcile:' . $attempt->id
                            );
                            $attempt->reservation_sync_state = $released ? 'released' : 'retry';
                            $attempt->save();
                            $result = $released ? 'definitive_failure_released' : 'reservation_release_not_applied';
                        } else {
                            $result = 'paid_state_prevented_release';
                        }
                    } else {
                        $result = 'unknown';
                    }
                }
            }
        } catch (Throwable $exception) {
            $result = 'retry';
            $error = mb_substr($exception->getMessage(), 0, 4000);
            $attempt->last_reconciled_at = now();
            $attempt->reconciliation_retry_count++;
            $attempt->reservation_sync_state = $attempt->verification_state === 'succeeded' ? 'retry' : $attempt->reservation_sync_state;
            $attempt->save();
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
        $client = new SoapClient(config('services.behpardasht.wsdl'), [
            'encoding' => 'UTF-8',
            'exceptions' => true,
            'connection_timeout' => 15,
        ]);
        $response = $client->bpVerifySettleRequest([
            'terminalId' => config('services.behpardasht.terminal_id'),
            'userName' => config('services.behpardasht.username'),
            'userPassword' => config('services.behpardasht.password'),
            'orderId' => (int) $attempt->gateway_order_id,
            'saleOrderId' => (int) $attempt->sale_order_id,
            'saleReferenceId' => (int) $attempt->sale_reference_id,
        ]);

        return (string) $response->return;
    }

    private function persistVerifiedPayment(PaymentAttempt $attempt, string $code): void
    {
        DB::transaction(function () use ($attempt, $code) {
            $order = Order::whereKey($attempt->order_id)->lockForUpdate()->firstOrFail();
            $lockedAttempt = PaymentAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            $lockedAttempt->verification_state = 'succeeded';
            $lockedAttempt->settlement_state = $code === '45' ? 'settled' : 'verified';
            $lockedAttempt->gateway_response_code = $code;
            $lockedAttempt->verified_at = $lockedAttempt->verified_at ?: now();
            $lockedAttempt->reservation_sync_state = 'pending';
            $lockedAttempt->last_reconciled_at = now();
            $lockedAttempt->reconciliation_retry_count++;
            $lockedAttempt->save();
            $order->is_payment = true;
            $order->status = 'processing';
            $order->transaction_id = $lockedAttempt->sale_reference_id;
            $order->payment_data = ['gateway' => 'behpardasht', 'attempt_id' => $lockedAttempt->id, 'verify_settle_code' => $code, 'sale_reference_id' => $lockedAttempt->sale_reference_id];
            $order->save();
        });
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
