<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Services\BehpardashtGateway;
use App\Services\BehpardashtOutcome;
use App\Services\StoreOrderCoordinator;
use App\Services\StoreReservationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class StoreReservationController extends Controller
{
    public function resolvePaidConflict(Request $request, StoreReservationService $reservations, StoreOrderCoordinator $coordinator)
    {
        $data = $request->validate([
            'order_id' => ['required', 'integer', 'min:1'], 'reservation_id' => ['required', 'integer', 'min:1'],
            'operator_id' => ['required', 'integer', 'min:1'], 'operator_name' => ['required', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
            'confirm_resolution' => ['required', 'accepted'], 'idempotency_key' => ['required', 'string', 'max:100'],
        ]);
        $order = Order::find($data['order_id']);
        if (!$order || !$order->is_payment || $order->payment_decision_state !== 'conflict') {
            return response()->json(['status' => 'not_resolvable'], 409);
        }
        $attempt = PaymentAttempt::where('order_id', $order->id)->where('verification_state', 'succeeded')->latest('id')->first();
        if (!$attempt) return response()->json(['status' => 'verified_attempt_missing'], 409);
        $otherPendingAttempt = PaymentAttempt::where('order_id', $order->id)->where('id', '<>', $attempt->id)
            ->where(function ($query) {
                $query->whereIn('request_state', ['initiating', 'redirected', 'uncertain'])
                    ->orWhereIn('verification_state', ['pending', 'uncertain']);
            })->exists();
        if ($otherPendingAttempt) return response()->json(['status' => 'other_attempt_pending'], 409);

        $targetReservationId = (int) $data['reservation_id'];
        $currentReservation = \App\Models\Warehouse\StoreReservation::whereKey($targetReservationId)
            ->whereHas('storeOrder', fn ($query) => $query->where('external_order_id', $order->id))->first();
        if (!$currentReservation || $currentReservation->state === 'released') {
            try {
                $replacement = $reservations->reserveOrder($order, 'manual-replacement:' . $order->id . ':' . $data['idempotency_key']);
                $targetReservationId = (int) $replacement->id;
            } catch (Throwable $e) {
                Log::warning('Paid conflict replacement reservation could not be created.', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                return response()->json(['status' => 'stock_or_warehouse_unavailable', 'message' => 'Replacement could not be reserved; leave the case for refund review. No refund was marked complete.'], 409);
            }
        }
        try {
            $result = $coordinator->resolvePaidConflictWithReservation((int) $order->id, (int) $attempt->id,
                $targetReservationId, (int) $data['operator_id'], $data['operator_name'], $data['reason']);
            return response()->json(['status' => $result['applied'] ? 'resolved' : 'retry_pending', 'reservation_id' => $targetReservationId], $result['applied'] ? 200 : 202);
        } catch (Throwable $e) {
            Log::warning('Paid conflict resolution awaits coordinator retry.', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            return response()->json(['status' => 'retry_pending', 'reservation_id' => $targetReservationId], 202);
        }
    }

    public function manualRelease(Request $request, BehpardashtGateway $gateway, StoreOrderCoordinator $coordinator)
    {
        $data = $request->validate([
            'order_id' => ['required', 'integer', 'min:1'],
            'reservation_id' => ['required', 'integer', 'min:1'],
            'operator_id' => ['required', 'integer', 'min:1'],
            'operator_name' => ['required', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
            'confirm_uncertain' => ['required', 'accepted'],
            'idempotency_key' => ['required', 'string', 'max:191'],
        ]);

        $order = Order::find($data['order_id']);
        if (!$order) return response()->json(['status' => 'unknown_order'], 404);
        if ($order->is_payment || $order->payment_decision_state === 'paid') {
            return response()->json(['status' => 'paid', 'message' => 'Paid reservations cannot be manually released.'], 409);
        }
        $attempt = PaymentAttempt::where('order_id', $order->id)
            ->where('reservation_id', (string) $data['reservation_id'])->latest('id')->first();
        if (!$attempt) return response()->json(['status' => 'missing_attempt', 'message' => 'No matching payment attempt was found.'], 409);
        $heldReservation = \App\Models\Warehouse\StoreReservation::whereKey($data['reservation_id'])
            ->where('external_order_id', $order->id)->first();
        if (!$heldReservation || !in_array($heldReservation->state, ['held', 'released'], true)) {
            return response()->json(['status' => 'reservation_not_held'], 409);
        }
        if ($heldReservation->state === 'held'
            && $heldReservation->created_at?->gt(now()->subMinutes(max(1, (int) config('services.store_coordinator.stale_minutes', 60))))) {
            return response()->json(['status' => 'reservation_not_stale'], 409);
        }

        $gatewayResult = 'unavailable';
        if ($attempt->sale_order_id && $attempt->sale_reference_id && $attempt->gateway_order_id) {
            try {
                $code = $gateway->verifySettle([
                    'terminalId' => config('services.behpardasht.terminal_id'),
                    'userName' => config('services.behpardasht.username'),
                    'userPassword' => config('services.behpardasht.password'),
                    'orderId' => (int) $attempt->gateway_order_id,
                    'saleOrderId' => (int) $attempt->sale_order_id,
                    'saleReferenceId' => (int) $attempt->sale_reference_id,
                ]);
                $gatewayResult = BehpardashtOutcome::isSuccess($code) ? 'paid' :
                    (BehpardashtOutcome::isDefinitiveVerificationFailure($code) ? 'failed' : 'uncertain');
                $coordinator->recordObservation((int) $order->id, (int) $attempt->id, 'manual_pre_release_verify', $code,
                    ['classification' => $gatewayResult]);
                if ($gatewayResult === 'paid') {
                    $decision = $coordinator->decide((int) $order->id, (int) $attempt->id, 'paid', $code,
                        'Gateway verification found payment during manual release review.', 'manual_gateway_reconciliation',
                        (int) $data['operator_id'], $data['idempotency_key'], $data['operator_name']);
                    return response()->json(['status' => $decision['conflict'] ? 'conflict' : 'paid'], 409);
                }
                if ($gatewayResult === 'failed') {
                    $decision = $coordinator->decide((int) $order->id, (int) $attempt->id, 'failed', $code,
                        'Gateway verification proved payment failure during operator review.', 'manual_gateway_reconciliation',
                        (int) $data['operator_id'], $data['idempotency_key'], $data['operator_name']);
                    return response()->json(['status' => $decision['conflict'] ? 'conflict' : 'released_after_gateway_failure'], $decision['conflict'] ? 409 : 200);
                }
            } catch (Throwable $e) {
                $gatewayResult = 'uncertain';
                $coordinator->recordObservation((int) $order->id, (int) $attempt->id, 'manual_pre_release_verify_exception', null,
                    ['error' => 'Gateway status remains uncertain.']);
                Log::warning('Manual release pre-check could not determine gateway status.', ['payment_attempt_id' => $attempt->id, 'error' => $e->getMessage()]);
            }
        }

        try {
            $decision = $coordinator->decide((int) $order->id, (int) $attempt->id, 'manual_release', null,
                $data['reason'] . ' [gateway=' . $gatewayResult . ']', 'manual_override', (int) $data['operator_id'],
                $data['idempotency_key'], $data['operator_name']);
            if ($decision['conflict']) return response()->json(['status' => 'conflict'], 409);
            return response()->json(['status' => $decision['applied'] ? 'released_manual_override' : 'pending_retry', 'gateway' => $gatewayResult], $decision['applied'] ? 200 : 202);
        } catch (Throwable $e) {
            Log::warning('Manual reservation release remains queued for coordinator retry.', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            return response()->json(['status' => 'pending_retry', 'message' => 'The decision is recorded where possible; reservation remains protected until MegaBag commits it.'], 202);
        }
    }
}
