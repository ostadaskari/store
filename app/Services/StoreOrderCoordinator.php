<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\Warehouse\StoreOrder;
use App\Models\Warehouse\StoreReservation;
use App\Models\Warehouse\StoreReservationItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Serializes every payment decision on MegaBag's store_orders gate. Network
 * calls must finish before calling this service. The local decision/outbox
 * commits before the warehouse transition, so a failed bridge is retryable.
 */
class StoreOrderCoordinator
{
    public function recordObservation(int $orderId, int $attemptId, string $kind, ?string $code, array $details = [], array $identifiers = []): void
    {
        $identifierMismatch = false;
        DB::transaction(function () use ($orderId, $attemptId, $kind, $code, $details, $identifiers, &$identifierMismatch): void {
            Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
            $attempt = PaymentAttempt::whereKey($attemptId)->where('order_id', $orderId)->lockForUpdate()->firstOrFail();
            $pendingIdentifiers = [];
            foreach (['sale_order_id', 'sale_reference_id', 'ref_id'] as $field) {
                if (isset($identifiers[$field]) && $attempt->{$field} && (string) $attempt->{$field} !== (string) $identifiers[$field]) {
                    $identifierMismatch = true;
                    continue;
                }
                if (isset($identifiers[$field])) $pendingIdentifiers[$field] = (string) $identifiers[$field];
            }
            if (!$identifierMismatch) foreach ($pendingIdentifiers as $field => $value) $attempt->{$field} = $value;
            if ($kind === 'callback') $attempt->callback_received_at = $attempt->callback_received_at ?: now();
            if ($identifierMismatch && $attempt->verification_state !== 'succeeded') {
                $attempt->verification_state = 'uncertain';
                $attempt->safe_response_details = array_merge((array) $attempt->safe_response_details, ['callback_identifier_conflict' => true]);
            }
            $attempt->save();

            $observationType = $identifierMismatch ? 'identifier_conflict' : $kind;
            $eventDetails = $identifierMismatch ? array_merge($details, ['reason' => 'Callback identifiers conflict with the stored attempt.']) : $details;
            $eventKey = hash('sha256', implode('|', [$attemptId, $observationType, (string) $code,
                (string) ($identifiers['sale_order_id'] ?? ''), (string) ($identifiers['sale_reference_id'] ?? ''), (string) ($identifiers['ref_id'] ?? '')]));
            DB::table('payment_attempt_observations')->insertOrIgnore([
                'payment_attempt_id' => $attemptId, 'event_key' => $eventKey,
                'observation_type' => $observationType, 'response_code' => $code,
                'identifiers' => json_encode($identifiers, JSON_UNESCAPED_UNICODE),
                'details' => json_encode($eventDetails, JSON_UNESCAPED_UNICODE),
                'observed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);

        // A best-effort warehouse snapshot powers the operator triage list. The
        // durable source remains the local observation table if MegaBag is down.
        try {
            $warehouse = DB::connection('warehouse');
            $warehouse->transaction(function () use ($warehouse, $orderId, $attemptId, $kind, $code, $details, $identifierMismatch): void {
                $gate = $warehouse->table('store_orders')->where('external_order_id', $orderId)->lockForUpdate()->first();
                if (!$gate) return;
                $attempt = DB::table('payment_attempts')->where('id', $attemptId)->first(['request_state', 'verification_state', 'last_reconciled_at']);
                $error = $identifierMismatch ? 'Callback identifiers conflict with the stored attempt.' : (str_contains($kind, 'exception')
                    ? (string) ($details['error'] ?? 'Gateway result uncertain.')
                    : (string) ($details['reason'] ?? ''));
                if ($error === '' && str_contains($kind, 'verify') && $code !== null
                    && !\App\Services\BehpardashtOutcome::isSuccess($code)
                    && !\App\Services\BehpardashtOutcome::isDefinitiveVerificationFailure($code)) {
                    $error = 'Gateway Verify result remains uncertain; response code ' . $code . '.';
                }
                $warehouse->table('store_orders')->where('id', $gate->id)->update([
                    'payment_attempt_id' => $attemptId,
                    'payment_attempt_state' => $attempt ? $attempt->verification_state . '/' . $attempt->request_state : $kind,
                    'last_payment_check_at' => now(), 'last_payment_error' => $error !== '' ? mb_substr($error, 0, 1000) : null,
                ]);
                if (isset($gate->id)) {
                    $reservationId = DB::table('payment_attempts')->where('id', $attemptId)->value('reservation_id');
                    if ($reservationId) $warehouse->table('store_reservations')->where('id', (int) $reservationId)->update(['last_reconciled_at' => now()]);
                }
            }, 3);
        } catch (Throwable $e) {
            Log::warning('Payment observation saved locally; MegaBag snapshot update will retry.', ['payment_attempt_id' => $attemptId, 'error' => \App\Services\DatabaseConnectionFailure::safeMessage($e)]);
        }
        if ($identifierMismatch) throw new RuntimeException('Gateway callback identifiers conflict with the stored payment attempt.');
    }

    /** Final decisions: paid, failed, or manual_release. Unknown outcomes are observations only. */
    public function decide(int $orderId, int $attemptId, string $decision, ?string $gatewayCode, string $reason = '', string $actorType = 'gateway', ?int $actorId = null, ?string $idempotencyKey = null, ?string $actorName = null): array
    {
        if (!in_array($decision, ['paid', 'failed', 'manual_release'], true)) {
            throw new RuntimeException('Unsupported final payment decision.');
        }

        $warehouse = DB::connection('warehouse');
        $outboxId = null;
        $result = ['decision' => $decision, 'conflict' => false, 'applied' => false];

        // The warehouse order row is the cross-process serialization gate.
        $warehouse->transaction(function () use ($warehouse, $orderId, $attemptId, $decision, $gatewayCode, $reason, $actorType, $actorId, $idempotencyKey, $actorName, &$outboxId, &$result): void {
            $gate = $warehouse->table('store_orders')->where('external_order_id', $orderId)->lockForUpdate()->first();
            if (!$gate) throw new RuntimeException('Warehouse order gate is missing; payment decision failed closed.');

            // Complete the MegaBag portion of the canonical lock order before
            // locking ShirazChip rows. The reservation reference is immutable.
            $attemptReference = DB::table('payment_attempts')->where('id', $attemptId)->where('order_id', $orderId)->first(['reservation_id']);
            $reservationId = (int) ($attemptReference->reservation_id ?? 0);
            if ($reservationId < 1) throw new RuntimeException('The payment attempt has no reservation; decision failed closed.');
            $reservationRows = $warehouse->table('store_reservations')->where('store_order_id', $gate->id)->orderBy('id')->lockForUpdate()->get();
            $reservationGate = $reservationRows->firstWhere('id', $reservationId);
            if (!$reservationGate) throw new RuntimeException('The matching warehouse reservation is missing; decision failed closed.');
            if ($decision === 'manual_release' && $reservationGate->state !== 'held') {
                $currentLocal = DB::table('orders')->where('id', $orderId)->first(['payment_decision_state', 'payment_decision_version', 'payment_decision_attempt_id']);
                $priorEventKey = 'payment-decision:' . $orderId . ':v' . (int) ($currentLocal->payment_decision_version ?? 0)
                    . ':attempt:' . $attemptId . ':manual_release';
                $isSameCommittedOverride = $reservationGate->state === 'released'
                    && ($currentLocal->payment_decision_state ?? '') === 'manual_release'
                    && (int) ($currentLocal->payment_decision_attempt_id ?? 0) === $attemptId
                    && $warehouse->table('store_order_command_events')->where('event_key', $priorEventKey)->exists();
                if (!$isSameCommittedOverride) throw new RuntimeException('Manual override is allowed only for a currently held reservation.');
            }
            if ($decision === 'manual_release' && $gate->payment_state === 'paid') {
                throw new RuntimeException('Warehouse already records this order as paid; manual release is blocked.');
            }
            $reservationIds = $reservationRows->pluck('id');
            $warehouse->table('store_reservation_items')->whereIn('reservation_id', $reservationIds)->orderBy('id')->lockForUpdate()->get();
            $activeReservationIds = $reservationRows->whereIn('state', ['held', 'paid', 'partially_fulfilled', 'cod_held'])->pluck('id')->values();

            DB::transaction(function () use ($orderId, $attemptId, $decision, $gatewayCode, $reason, $actorType, $actorId, $idempotencyKey, $actorName, $reservationId, $reservationGate, $activeReservationIds, &$outboxId, &$result): void {
                $order = Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
                $attempt = PaymentAttempt::whereKey($attemptId)->where('order_id', $orderId)->lockForUpdate()->firstOrFail();
                if ((int) $attempt->reservation_id !== $reservationId) throw new RuntimeException('Reservation reference changed during coordination.');
                $current = (string) ($order->payment_decision_state ?? 'undecided');
                $currentAttemptId = (int) ($order->payment_decision_attempt_id ?? 0);
                $effective = $decision;

                $newAttemptAfterReleasedFailure = $currentAttemptId > 0 && $currentAttemptId !== $attemptId
                    && $attemptId > $currentAttemptId && in_array($current, ['failed', 'manual_release'], true)
                    && $reservationGate->state === 'held' && $activeReservationIds->count() === 1
                    && (int) $activeReservationIds->first() === $reservationId;
                if ($newAttemptAfterReleasedFailure && !in_array($decision, ['paid', 'failed'], true)) $newAttemptAfterReleasedFailure = false;
                if ($currentAttemptId > 0 && $currentAttemptId !== $attemptId && !$newAttemptAfterReleasedFailure) {
                    $effective = 'conflict';
                    $result['conflict'] = true;
                } elseif (in_array($current, ['paid', 'failed', 'manual_release'], true) && $current !== $decision && !$newAttemptAfterReleasedFailure) {
                    $effective = 'conflict';
                    $result['conflict'] = true;
                } elseif ($current === 'conflict') {
                    $effective = 'conflict';
                    $result['conflict'] = true;
                }

                if ($decision === 'paid' && in_array((string) $reservationGate->state, ['released', 'canceled', 'conflict'], true)) {
                    $effective = 'conflict'; $result['conflict'] = true;
                }
                if ($decision === 'failed' && in_array((string) $reservationGate->state, ['paid', 'partially_fulfilled', 'fulfilled'], true)) {
                    $effective = 'conflict'; $result['conflict'] = true;
                }

                $version = (int) ($order->payment_decision_version ?? 0);
                if ($effective !== $current || $version === 0) $version++;
                $order->payment_decision_version = $version;
                $order->payment_decision_state = $effective;
                $order->payment_decision_attempt_id = $attemptId;

                if ($decision === 'paid') {
                    $attempt->verification_state = 'succeeded';
                    $attempt->verified_at = $attempt->verified_at ?: now();
                    $attempt->gateway_response_code = $gatewayCode;
                    if ($effective === 'paid') {
                        $order->is_payment = true;
                        $order->status = 'processing';
                        $order->transaction_id = $attempt->sale_reference_id;
                        $order->payment_data = ['gateway' => 'behpardasht', 'attempt_id' => $attempt->id,
                            'verify_settle_code' => $gatewayCode, 'sale_reference_id' => $attempt->sale_reference_id];
                    } else {
                        $order->is_payment = true; // actual gateway evidence is retained
                        $order->status = 'payment_conflict';
                    }
                } elseif ($decision === 'failed') {
                    if ($effective === 'failed') {
                        $attempt->verification_state = 'failed';
                        $attempt->request_state = 'failed';
                        $order->is_payment = false;
                        $order->status = 'failed';
                    } else {
                        $order->status = 'payment_conflict';
                    }
                    $attempt->gateway_response_code = $gatewayCode;
                } else {
                    $order->status = 'manual_review';
                    $attempt->verification_state = in_array($attempt->verification_state, ['succeeded', 'failed'], true) ? $attempt->verification_state : 'uncertain';
                }

                $attempt->reservation_sync_state = 'pending';
                $attempt->save();
                $order->save();

                $key = 'payment-decision:' . $orderId . ':v' . $version . ':attempt:' . $attemptId . ':' . $effective;
                $payload = [
                    'external_order_id' => $orderId,
                    'payment_attempt_id' => $attemptId,
                    'reservation_id' => $attempt->reservation_id,
                    'decision_version' => $version,
                    'decision' => $effective,
                    'requested_decision' => $decision,
                    'reason' => $reason,
                    'actor_type' => $actorType,
                    'actor_id' => $actorId,
                    'actor_name' => $actorName,
                    'gateway_response_code' => $gatewayCode,
                    'client_idempotency_key' => $idempotencyKey,
                ];
                $existing = DB::table('payment_reservation_outbox')->where('order_id', $orderId)->where('decision_version', $version)->first();
                if ($existing) {
                    $outboxId = (int) $existing->id;
                } else {
                    $outboxId = (int) DB::table('payment_reservation_outbox')->insertGetId([
                        'order_id' => $orderId, 'payment_attempt_id' => $attemptId,
                        'decision_version' => $version, 'decision' => $effective,
                        'idempotency_key' => $key, 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                        'state' => 'pending', 'available_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                $result['decision'] = $effective;
                $result['decision_version'] = $version;
            }, 3); // This commit is durable before MegaBag is changed.

            $result['applied'] = $this->applyWarehouseDecision($warehouse, $orderId, $attemptId, (int) $outboxId, $result['decision_version']);
        }, 3);

        $this->markOutboxApplied((int) $outboxId);
        return $result;
    }

    public function retryPendingOutbox(int $limit = 100): int
    {
        $ids = DB::table('payment_reservation_outbox')->whereIn('state', ['pending', 'retry'])
            ->where('available_at', '<=', now())->orderBy('id')->limit($limit)->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            try {
                if ($this->retryOutbox((int) $id)) $count++;
            } catch (Throwable $e) {
                DB::table('payment_reservation_outbox')->where('id', $id)->update([
                    'state' => 'retry', 'attempt_count' => DB::raw('attempt_count + 1'),
                    'last_error' => mb_substr(\App\Services\DatabaseConnectionFailure::safeMessage($e), 0, 4000), 'available_at' => now()->addMinutes(1), 'updated_at' => now(),
                ]);
                Log::warning('Payment reservation outbox retry failed.', ['outbox_id' => $id, 'error' => \App\Services\DatabaseConnectionFailure::safeMessage($e)]);
            }
        }
        return $count;
    }

    /** Commercial status changes share the order gate but never mutate payment state. */
    public function updateCommercialStatus(int $orderId, string $newStatus): Order
    {
        $candidate = Order::findOrFail($orderId);
        if (!$candidate->checkout_idempotency_key) {
            return DB::transaction(function () use ($orderId, $newStatus): Order {
                $order = Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
                $this->assertCommercialTransition($order, $newStatus, false, null);
                $order->status = $newStatus; $order->save();
                return $order->load('user');
            }, 3);
        }

        $warehouse = DB::connection('warehouse');
        return $warehouse->transaction(function () use ($warehouse, $orderId, $newStatus): Order {
            $gate = $warehouse->table('store_orders')->where('external_order_id', $orderId)->lockForUpdate()->first();
            if (!$gate) throw new RuntimeException('Warehouse order gate is missing; status update failed closed.');
            $reservations = $warehouse->table('store_reservations')->where('store_order_id', $gate->id)->orderBy('id')->lockForUpdate()->get();
            $reservationIds = $reservations->pluck('id');
            if ($reservationIds->isNotEmpty()) $warehouse->table('store_reservation_items')->whereIn('reservation_id', $reservationIds)->orderBy('id')->lockForUpdate()->get();

            return DB::transaction(function () use ($orderId, $newStatus, $reservations): Order {
                $order = Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
                PaymentAttempt::where('order_id', $orderId)->orderByDesc('id')->lockForUpdate()->first();
                $latestReservation = $reservations->sortByDesc('generation')->first();
                $this->assertCommercialTransition($order, $newStatus, true, $latestReservation);
                $order->status = $newStatus; $order->save();
                return $order->load('user');
            }, 3);
        }, 3);
    }

    public function resolvePaidConflictWithReservation(int $orderId, int $attemptId, int $reservationId, int $operatorId, string $operatorName, string $reason): array
    {
        $freshOrder = Order::findOrFail($orderId);
        $freshAttempt = PaymentAttempt::where('order_id', $orderId)->findOrFail($attemptId);
        if ($freshOrder->payment_decision_state === 'paid' && (int) $freshOrder->payment_decision_attempt_id === $attemptId
            && (int) $freshAttempt->reservation_id === $reservationId) {
            return $this->decide($orderId, $attemptId, 'paid', $freshAttempt->gateway_response_code, $reason, 'conflict_resolution', $operatorId, null, $operatorName);
        }

        $warehouse = DB::connection('warehouse');
        $outboxId = 0; $result = ['decision' => 'paid', 'conflict' => false, 'applied' => false];
        $warehouse->transaction(function () use ($warehouse, $orderId, $attemptId, $reservationId, $operatorId, $operatorName, $reason, &$outboxId, &$result): void {
            $gate = $warehouse->table('store_orders')->where('external_order_id', $orderId)->lockForUpdate()->first();
            if (!$gate) throw new RuntimeException('Warehouse order gate is missing; conflict resolution failed closed.');
            $reservationRows = $warehouse->table('store_reservations')->where('store_order_id', $gate->id)->orderBy('id')->lockForUpdate()->get();
            $reservation = $reservationRows->firstWhere('id', $reservationId);
            if (!$reservation || !in_array($reservation->state, ['held', 'paid', 'partially_fulfilled', 'fulfilled'], true)) {
                throw new RuntimeException('A replacement reservation must be active before resolving this conflict.');
            }
            $reservationIds = $reservationRows->pluck('id');
            $warehouse->table('store_reservation_items')->whereIn('reservation_id', $reservationIds)->orderBy('id')->lockForUpdate()->get();

            DB::transaction(function () use ($orderId, $attemptId, $reservationId, $operatorId, $operatorName, $reason, $gate, $reservation, &$outboxId): void {
                $order = Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
                $attempt = PaymentAttempt::whereKey($attemptId)->where('order_id', $orderId)->lockForUpdate()->firstOrFail();
                if ($order->payment_decision_state !== 'conflict' || !$order->is_payment || $attempt->verification_state !== 'succeeded') {
                    throw new RuntimeException('Conflict resolution requires a verified paid order in conflict state.');
                }
                if ((int) $attempt->reservation_id !== $reservationId) {
                    $attempt->reservation_id = (string) $reservationId;
                }
                $version = (int) $order->payment_decision_version + 1;
                $order->payment_decision_version = $version;
                $order->payment_decision_state = 'paid';
                $order->payment_decision_attempt_id = $attemptId;
                $order->status = 'processing';
                $order->save();
                $attempt->reservation_sync_state = 'pending'; $attempt->save();
                $key = 'payment-decision:' . $orderId . ':v' . $version . ':attempt:' . $attemptId . ':paid';
                $payload = [
                    'external_order_id' => $orderId, 'payment_attempt_id' => $attemptId,
                    'reservation_id' => $reservationId, 'decision_version' => $version, 'decision' => 'paid',
                    'requested_decision' => 'paid', 'reason' => $reason, 'actor_type' => 'conflict_resolution',
                    'actor_id' => $operatorId, 'actor_name' => $operatorName, 'gateway_response_code' => $attempt->gateway_response_code,
                ];
                $outboxId = (int) DB::table('payment_reservation_outbox')->insertGetId([
                    'order_id' => $orderId, 'payment_attempt_id' => $attemptId, 'decision_version' => $version,
                    'decision' => 'paid', 'idempotency_key' => $key,
                    'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'state' => 'pending',
                    'available_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }, 3);
            $row = DB::table('payment_reservation_outbox')->find($outboxId);
            $result['decision_version'] = (int) $row->decision_version;
            $result['applied'] = $this->applyWarehouseDecision($warehouse, $orderId, $attemptId, $outboxId, $result['decision_version']);
            $warehouse->table('store_operational_audits')->insertOrIgnore([
                'event_key' => 'conflict-resolution-audit:' . $row->idempotency_key,
                'actor_id' => $operatorId, 'event_type' => 'paid_conflict_resolved', 'entity_type' => 'store_order',
                'entity_id' => $gate->id, 'reason' => $reason,
                'details' => json_encode(['reservation_id' => $reservationId, 'attempt_id' => $attemptId,
                    'decision_version' => $result['decision_version'], 'from_state' => 'conflict', 'to_state' => 'paid', 'operator_name' => $operatorName], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);
        }, 3);
        $this->markOutboxApplied($outboxId);
        return $result;
    }

    private function assertCommercialTransition(Order $order, string $newStatus, bool $isStoreOrder, ?object $reservation): void
    {
        if (!$order->is_payment && in_array($newStatus, ['processing', 'delivered', 'completed'], true)) {
            throw new \DomainException('An unpaid order cannot enter fulfillment or completion.');
        }
        if ($order->is_payment && in_array($newStatus, ['failed', 'canceled', 'cancelled'], true)) {
            throw new \DomainException('A paid order requires the authorized refund and reservation workflow.');
        }
        $blockedStates = $newStatus === 'failed' ? ['held', 'paid', 'partially_fulfilled'] : ['held', 'paid', 'partially_fulfilled', 'cod_held'];
        if (in_array($newStatus, ['failed', 'canceled', 'cancelled'], true) && $reservation
            && in_array((string) $reservation->state, $blockedStates, true)) {
            throw new \DomainException('An active reservation must be resolved through the reservation workflow first.');
        }
        if (in_array($newStatus, ['delivered', 'completed'], true) && $isStoreOrder
            && (!$reservation || $reservation->state !== 'fulfilled' || $order->warehouse_fulfillment_state !== 'fulfilled')) {
            throw new \DomainException('Warehouse fulfillment is not fully committed and synchronized.');
        }
    }

    private function retryOutbox(int $id): bool
    {
        $row = DB::table('payment_reservation_outbox')->find($id);
        if (!$row) return false;
        $warehouse = DB::connection('warehouse');
        $applied = false;
        $warehouse->transaction(function () use ($warehouse, $row, $id, &$applied): void {
            $gate = $warehouse->table('store_orders')->where('external_order_id', $row->order_id)->lockForUpdate()->first();
            if (!$gate) throw new RuntimeException('Warehouse order gate is missing for outbox retry.');
            $payload = json_decode((string) $row->payload, true) ?: [];
            $reservationId = (int) ($payload['reservation_id'] ?? 0);
            if ($reservationId < 1) throw new RuntimeException('Outbox command has no reservation reference.');
            $reservation = $warehouse->table('store_reservations')->where('id', $reservationId)->where('store_order_id', $gate->id)->lockForUpdate()->first();
            if (!$reservation) throw new RuntimeException('Warehouse reservation is unavailable for outbox retry.');
            $warehouse->table('store_reservation_items')->where('reservation_id', $reservationId)->orderBy('id')->lockForUpdate()->get();

            DB::transaction(function () use ($row, $id, &$applied, $warehouse, $gate): void {
                Order::whereKey($row->order_id)->lockForUpdate()->firstOrFail();
                PaymentAttempt::whereKey($row->payment_attempt_id)->lockForUpdate()->firstOrFail();
                $lockedOutbox = DB::table('payment_reservation_outbox')->where('id', $id)->lockForUpdate()->first();
                if (!$lockedOutbox || !in_array($lockedOutbox->state, ['pending', 'retry'], true)) return;
                $latest = DB::table('orders')->where('id', $row->order_id)->first(['payment_decision_version', 'payment_decision_state']);
                if ((int) $latest->payment_decision_version !== (int) $lockedOutbox->decision_version
                    || (string) $latest->payment_decision_state !== (string) $lockedOutbox->decision) {
                    DB::table('payment_reservation_outbox')->where('id', $id)->update(['state' => 'superseded', 'updated_at' => now()]);
                    return;
                }
                $applied = $this->applyWarehouseDecision($warehouse, (int) $row->order_id, (int) $row->payment_attempt_id, $id, (int) $lockedOutbox->decision_version);
            }, 3);
        }, 3);
        if ($applied) $this->markOutboxApplied($id);
        return $applied;
    }

    private function applyWarehouseDecision($warehouse, int $orderId, int $attemptId, int $outboxId, int $version): bool
    {
        $outbox = DB::table('payment_reservation_outbox')->find($outboxId);
        if (!$outbox) throw new RuntimeException('Payment decision outbox row disappeared.');
        $payload = json_decode((string) $outbox->payload, true) ?: [];
        $eventKey = 'payment-decision:' . $orderId . ':v' . $version . ':attempt:' . $attemptId . ':' . $outbox->decision;
        if ($warehouse->table('store_order_command_events')->where('event_key', $eventKey)->exists()) return true;

        // Refresh the latest local decision while holding the warehouse gate. A stale release can never outrun a later callback decision.
        $latest = DB::table('orders')->where('id', $orderId)->first(['payment_decision_version', 'payment_decision_state']);
        if (!$latest || (int) $latest->payment_decision_version !== $version || (string) $latest->payment_decision_state !== (string) $outbox->decision) {
            DB::table('payment_reservation_outbox')->where('id', $outboxId)->update(['state' => 'superseded', 'updated_at' => now()]);
            return false;
        }

        $gate = $warehouse->table('store_orders')->where('external_order_id', $orderId)->lockForUpdate()->first();
        if (!$gate) throw new RuntimeException('Warehouse order gate disappeared.');
        if ((int) ($gate->payment_decision_version ?? 0) > $version) {
            $warehouse->table('store_order_command_events')->insertOrIgnore([
                'event_key' => $eventKey, 'store_order_id' => $gate->id, 'decision_version' => $version,
                'payment_attempt_id' => $attemptId, 'decision' => (string) $outbox->decision, 'result' => 'stale', 'created_at' => now(),
            ]);
            return true;
        }

        $reservationId = (int) ($payload['reservation_id'] ?? 0);
        $reservation = $reservationId ? StoreReservation::whereKey($reservationId)->where('store_order_id', $gate->id)->lockForUpdate()->first() : null;
        $eventResult = 'applied';
        $fromState = $reservation?->state;
        if (in_array($outbox->decision, ['paid', 'manual_release'], true) && !$reservation) {
            throw new RuntimeException('The coordinated decision has no matching warehouse reservation.');
        }

        if ($outbox->decision === 'paid') {
            if (in_array($reservation->state, ['held', 'paid', 'partially_fulfilled', 'fulfilled'], true)) {
                if ($reservation->state === 'held') {
                    $reservation->state = 'paid'; $reservation->paid_at = now(); $reservation->save();
                }
                $warehouse->table('store_orders')->where('id', $gate->id)->update([
                    'payment_state' => 'paid', 'order_state' => in_array($reservation->state, ['partially_fulfilled', 'fulfilled'], true) ? $reservation->state : 'processing',
                    'payment_decision_version' => $version, 'payment_decision_state' => 'paid', 'last_synced_at' => now(),
                ]);
            } else {
                $eventResult = 'late_success_conflict';
                $warehouse->table('store_orders')->where('id', $gate->id)->update([
                    'payment_state' => 'conflict', 'order_state' => 'payment_conflict', 'payment_decision_version' => $version,
                    'payment_decision_state' => 'conflict', 'laravel_sync_state' => 'conflict', 'last_sync_error' => 'Late successful payment after reservation release or ineligible state.',
                ]);
            }
        } elseif ($outbox->decision === 'failed') {
            if ($reservation && $reservation->state === 'held' && $gate->payment_state !== 'paid') {
                $items = StoreReservationItem::where('reservation_id', $reservation->id)->orderBy('id')->lockForUpdate()->get();
                foreach ($items as $item) {
                    $qty = (int) $item->qty_remaining;
                    if ($qty > 0) {
                        $item->qty_released += $qty; $item->qty_remaining = 0; $item->state = 'released'; $item->save();
                        $warehouse->table('store_reservation_events')->insertOrIgnore([
                            'reservation_id' => $reservation->id, 'reservation_item_id' => $item->id,
                            'event_key' => $eventKey . ':item:' . $item->id, 'event_type' => 'quantity_released',
                            'qty_delta' => -$qty, 'from_state' => 'active', 'to_state' => 'released',
                            'reason' => (string) ($payload['reason'] ?? 'Definitive payment failure.'), 'actor_type' => (string) ($payload['actor_type'] ?? 'shirazchip_coordinator'),
                            'actor_id' => $payload['actor_id'] ?? null, 'external_reference' => (string) $orderId, 'created_at' => now(),
                        ]);
                    }
                }
                $reservation->state = 'released'; $reservation->released_at = now();
                $reservation->release_reason = mb_substr((string) ($payload['reason'] ?? 'Definitive payment failure.'), 0, 120); $reservation->save();
                $warehouse->table('store_orders')->where('id', $gate->id)->update([
                    'payment_state' => 'failed', 'order_state' => 'payment_failed', 'payment_decision_version' => $version,
                    'payment_decision_state' => 'failed', 'last_synced_at' => now(),
                ]);
            } elseif (($reservation && in_array($reservation->state, ['paid', 'partially_fulfilled', 'fulfilled'], true))
                || $gate->payment_state === 'paid') {
                $eventResult = 'conflict_preserved_paid_reservation';
                $warehouse->table('store_orders')->where('id', $gate->id)->update([
                    'payment_state' => 'conflict', 'order_state' => 'payment_conflict', 'payment_decision_version' => $version,
                    'payment_decision_state' => 'conflict', 'laravel_sync_state' => 'conflict',
                ]);
            } else {
                $warehouse->table('store_orders')->where('id', $gate->id)->update([
                    'payment_state' => 'failed', 'order_state' => 'payment_failed', 'payment_decision_version' => $version,
                    'payment_decision_state' => 'failed', 'last_synced_at' => now(),
                ]);
            }
        } elseif ($outbox->decision === 'manual_release') {
            if ($reservation && $reservation->state === 'held') {
                $items = StoreReservationItem::where('reservation_id', $reservation->id)->orderBy('id')->lockForUpdate()->get();
                foreach ($items as $item) {
                    $qty = (int) $item->qty_remaining;
                    if ($qty <= 0) continue;
                    $item->qty_released += $qty; $item->qty_remaining = 0; $item->state = 'released'; $item->save();
                    $warehouse->table('store_reservation_events')->insertOrIgnore([
                        'reservation_id' => $reservation->id, 'reservation_item_id' => $item->id,
                        'event_key' => $eventKey . ':item:' . $item->id, 'event_type' => 'manual_override_release',
                        'qty_delta' => -$qty, 'from_state' => 'active', 'to_state' => 'released',
                        'reason' => (string) ($payload['reason'] ?? 'Operator manual override.'), 'actor_type' => 'manual_override',
                        'actor_id' => $payload['actor_id'] ?? null, 'external_reference' => (string) $orderId, 'created_at' => now(),
                    ]);
                }
                $reservation->state = 'released'; $reservation->released_at = now(); $reservation->release_reason = 'manual_override'; $reservation->save();
                $warehouse->table('store_operational_audits')->insertOrIgnore([
                    'event_key' => 'manual-release-audit:' . $eventKey, 'actor_id' => $payload['actor_id'] ?? null,
                    'event_type' => 'manual_reservation_release', 'entity_type' => 'store_order', 'entity_id' => $gate->id,
                    'reason' => (string) ($payload['reason'] ?? 'Operator manual override.'),
                    'details' => json_encode(['reservation_id' => $reservation->id, 'decision_version' => $version,
                        'from_state' => $fromState, 'to_state' => 'released', 'external_order_id' => $orderId,
                        'operator_name' => $payload['actor_name'] ?? null], JSON_UNESCAPED_UNICODE),
                    'created_at' => now(),
                ]);
            }
            $warehouse->table('store_orders')->where('id', $gate->id)->update([
                'payment_state' => 'manual_review', 'order_state' => 'manual_review', 'payment_decision_version' => $version,
                'payment_decision_state' => 'manual_release', 'last_synced_at' => now(),
            ]);
        } else { // Local decision conflict: block fulfillment and never resurrect/release here.
            $eventResult = 'conflict';
            $warehouse->table('store_orders')->where('id', $gate->id)->update([
                'payment_state' => 'conflict', 'order_state' => 'payment_conflict', 'payment_decision_version' => $version,
                'payment_decision_state' => 'conflict', 'laravel_sync_state' => 'conflict', 'last_sync_error' => 'Conflicting payment evidence requires manual review.',
            ]);
        }

        $warehouse->table('store_order_command_events')->insertOrIgnore([
            'event_key' => $eventKey, 'store_order_id' => $gate->id, 'payment_attempt_id' => $attemptId, 'decision_version' => $version,
            'decision' => (string) $outbox->decision, 'result' => $eventResult, 'created_at' => now(),
        ]);
        if ($reservation) $warehouse->table('store_reservation_events')->insertOrIgnore([
            'reservation_id' => $reservation->id, 'event_key' => $eventKey,
            'event_type' => $eventResult === 'late_success_conflict' ? 'payment_conflict' : 'payment_' . $outbox->decision,
            'qty_delta' => 0, 'from_state' => $fromState, 'to_state' => $reservation?->state,
            'reason' => (string) ($payload['reason'] ?? 'Coordinated payment decision.'),
            'actor_type' => (string) ($payload['actor_type'] ?? 'shirazchip'), 'actor_id' => $payload['actor_id'] ?? null,
            'external_reference' => (string) $orderId, 'created_at' => now(),
        ]);
        if (str_starts_with((string) ($payload['actor_type'] ?? ''), 'manual_gateway_')) {
            $warehouse->table('store_operational_audits')->insertOrIgnore([
                'event_key' => 'manual-gateway-audit:' . $eventKey, 'actor_id' => $payload['actor_id'] ?? null,
                'event_type' => 'manual_gateway_payment_review', 'entity_type' => 'store_order', 'entity_id' => $gate->id,
                'reason' => (string) ($payload['reason'] ?? 'Operator requested gateway verification.'),
                'details' => json_encode(['reservation_id' => $reservation?->id, 'attempt_id' => $attemptId,
                    'decision_version' => $version, 'decision' => $outbox->decision,
                    'from_state' => $fromState, 'to_state' => $reservation?->state,
                    'operator_name' => $payload['actor_name'] ?? null, 'gateway_response_code' => $payload['gateway_response_code'] ?? null], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);
        }
        return true;
    }

    private function markOutboxApplied(int $id): void
    {
        $row = DB::table('payment_reservation_outbox')->where('id', $id)->first(['decision', 'payment_attempt_id', 'order_id', 'decision_version']);
        if (!$row) return;
        DB::table('payment_reservation_outbox')->where('id', $id)->whereIn('state', ['pending', 'retry'])->update([
            'state' => 'applied', 'applied_at' => now(), 'last_error' => null, 'updated_at' => now(),
        ]);
        DB::transaction(function () use ($row): void {
            $order = Order::whereKey($row->order_id)->lockForUpdate()->first();
            $attempt = PaymentAttempt::whereKey($row->payment_attempt_id)->lockForUpdate()->first();
            if (!$order || !$attempt) return;
            if ((int) $order->payment_decision_attempt_id !== (int) $attempt->id) {
                $attempt->reservation_sync_state = match ($row->decision) { 'paid' => 'confirmed', 'failed', 'manual_release' => 'released', default => 'conflict' };
            } elseif ((int) $order->payment_decision_version === (int) $row->decision_version) {
                $attempt->reservation_sync_state = match ($order->payment_decision_state) {
                    'paid' => 'confirmed', 'failed', 'manual_release' => 'released', default => 'conflict',
                };
            } else {
                $attempt->reservation_sync_state = match ($order->payment_decision_state) {
                    'paid' => 'confirmed', 'failed', 'manual_release' => 'released', default => 'conflict',
                };
            }
            $attempt->save();
        }, 3);
    }
}
