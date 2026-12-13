<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Warehouse\StoreOrder;
use App\Models\Warehouse\StoreOrderItem;
use App\Models\Warehouse\StoreReservation;
use App\Models\Warehouse\StoreReservationItem;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class StoreReservationService
{
    /** Product-level reservation. It never picks or debits a physical lot. */
    public function reserveOrder(Order $order, ?string $idempotencyKey = null): StoreReservation
    {
        $order->loadMissing('items');
        $items = $order->items->sortBy('product_id')->values();
        if ($items->isEmpty()) throw new RuntimeException('An empty order cannot be reserved.');

        $key = $idempotencyKey ?: 'shirazchip:order:' . $order->id;
        $warehouse = DB::connection('warehouse');

        return $warehouse->transaction(function () use ($order, $items, $key, $warehouse) {
            $storeOrder = StoreOrder::where('external_order_id', $order->id)->lockForUpdate()->first();
            if (!$storeOrder) {
                $storeOrder = StoreOrder::create([
                    'external_order_id' => $order->id,
                    'order_number' => (string) $order->order_number,
                    'payment_method' => (string) $order->payment_method,
                    'payment_state' => $order->payment_method === 'cash' ? 'unpaid_cod' : 'pending',
                    'order_state' => (string) $order->status,
                    'original_total' => $order->total_amount,
                    'last_synced_at' => now(),
                ]);
            } else {
                $storeOrder->payment_method = (string) $order->payment_method;
                $storeOrder->payment_state = $order->payment_method === 'cash'
                    ? 'unpaid_cod'
                    : ($order->is_payment ? 'paid' : 'pending');
                $storeOrder->order_state = (string) $order->status;
                $storeOrder->original_total = $order->total_amount;
                $storeOrder->last_synced_at = now();
                $storeOrder->save();
            }

            $existing = StoreReservation::where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing) return $existing;

            $productIds = $items->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->sort()->values();
            // This row lock is the serialization point shared with all stock writers.
            $lockedIds = $warehouse->table('products')->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (count($lockedIds) !== $productIds->count()) throw new RuntimeException('One or more ordered warehouse products no longer exist.');

            $reservation = StoreReservation::create([
                'store_order_id' => $storeOrder->id,
                'external_order_id' => $order->id,
                'idempotency_key' => $key,
                'state' => $order->payment_method === 'cash' ? 'cod_held' : 'held',
                'payment_deadline_at' => $order->payment_method === 'cash' ? null : now()->addMinutes(30),
            ]);

            foreach ($items as $item) {
                $productId = (int) $item->product_id;
                $quantity = (int) $item->quantity;
                if ($quantity < 1) throw new RuntimeException('Order item quantities must be positive.');

                $lots = $warehouse->table('product_lots')->where('product_id', $productId)
                    ->where('lock', 0)->where('display_lock', 0)->orderBy('id')->lockForUpdate()->get(['id', 'qty_available']);
                $eligibleQty = (int) $lots->sum('qty_available');
                $reservedQty = (int) $warehouse->table('store_reservation_items as sri')
                    ->join('store_reservations as sr', 'sr.id', '=', 'sri.reservation_id')
                    ->where('sri.product_id', $productId)
                    ->whereIn('sr.state', ['held', 'paid', 'partially_fulfilled', 'cod_held'])
                    ->where('sri.state', 'active')->sum('sri.qty_remaining');

                if ($eligibleQty - $reservedQty < $quantity) throw new RuntimeException('Insufficient sellable inventory for product ' . $productId . '.');

                $storeItem = StoreOrderItem::firstOrCreate(
                    ['external_order_item_id' => $item->id],
                    [
                        'store_order_id' => $storeOrder->id,
                        'product_id' => $productId,
                        'part_number_snapshot' => optional($item->product)->part_number,
                        'original_requested_qty' => $quantity,
                        'proposed_qty' => $quantity,
                        'agreed_qty' => $quantity,
                        'unfulfilled_qty' => $quantity,
                        'unit_price_snapshot' => $item->price,
                        'discount_percent_snapshot' => $item->discount_percent ?? 0,
                    ]
                );
                StoreReservationItem::create([
                    'reservation_id' => $reservation->id,
                    'store_order_item_id' => $storeItem->id,
                    'external_order_item_id' => $item->id,
                    'product_id' => $productId,
                    'qty_reserved' => $quantity,
                    'qty_remaining' => $quantity,
                    'state' => 'active',
                ]);
            }

            $warehouse->table('store_reservation_events')->insert([
                'reservation_id' => $reservation->id,
                'event_key' => 'reservation-created:' . $key,
                'event_type' => 'created',
                'qty_delta' => 0,
                'from_state' => null,
                'to_state' => $reservation->state,
                'reason' => 'Created before payment redirect or COD fulfillment.',
                'actor_type' => 'shirazchip',
                'external_reference' => (string) $order->id,
                'created_at' => now(),
            ]);
            return $reservation;
        }, 3);
    }

    public function confirmPaid(int $reservationId, string $eventKey): bool
    {
        $warehouse = DB::connection('warehouse');
        return $warehouse->transaction(function () use ($reservationId, $eventKey, $warehouse) {
            $reservation = StoreReservation::whereKey($reservationId)->lockForUpdate()->firstOrFail();
            if (in_array($reservation->state, ['paid', 'partially_fulfilled', 'fulfilled'], true)) return true;
            if ($reservation->state !== 'held') throw new RuntimeException('Only an unpaid online hold can be confirmed as paid.');

            $reservation->state = 'paid';
            $reservation->paid_at = now();
            $reservation->save();
            $warehouse->table('store_orders')->where('id', $reservation->store_order_id)->update([
                'payment_state' => 'paid', 'order_state' => 'processing', 'last_synced_at' => now(),
            ]);
            $warehouse->table('store_reservation_events')->insertOrIgnore([
                'reservation_id' => $reservation->id,
                'event_key' => $eventKey,
                'event_type' => 'payment_confirmed',
                'from_state' => 'held', 'to_state' => 'paid',
                'reason' => 'Verified payment synchronized from ShirazChip.',
                'actor_type' => 'shirazchip',
                'external_reference' => (string) $reservation->external_order_id,
                'created_at' => now(),
            ]);
            return true;
        }, 3);
    }

    /** Release is guarded and called only for definitive failures or proven pre-submission failures. */
    public function releaseDefinitivelyFailed(int $reservationId, string $reason, string $eventKey): bool
    {
        $warehouse = DB::connection('warehouse');
        return $warehouse->transaction(function () use ($reservationId, $reason, $eventKey, $warehouse) {
            $reservation = StoreReservation::whereKey($reservationId)->lockForUpdate()->firstOrFail();
            if ($reservation->state === 'released') return true;
            if ($reservation->state !== 'held') return false;

            $items = StoreReservationItem::where('reservation_id', $reservation->id)->orderBy('id')->lockForUpdate()->get();
            foreach ($items as $item) {
                $remaining = (int) $item->qty_remaining;
                $item->qty_released = (int) $item->qty_released + $remaining;
                $item->qty_remaining = 0;
                $item->state = 'released';
                $item->save();
                if ($remaining > 0) {
                    $warehouse->table('store_reservation_events')->insertOrIgnore([
                        'reservation_id' => $reservation->id,
                        'reservation_item_id' => $item->id,
                        'event_key' => $eventKey . ':item:' . $item->id,
                        'event_type' => 'quantity_released',
                        'qty_delta' => -$remaining,
                        'from_state' => 'active',
                        'to_state' => 'released',
                        'reason' => $reason,
                        'actor_type' => 'shirazchip_reconciliation',
                        'external_reference' => (string) $reservation->external_order_id,
                        'created_at' => now(),
                    ]);
                }
            }
            $reservation->state = 'released';
            $reservation->released_at = now();
            $reservation->release_reason = $reason;
            $reservation->save();
            $warehouse->table('store_orders')->where('id', $reservation->store_order_id)->update([
                'payment_state' => 'failed',
                'order_state' => 'payment_failed',
                'last_synced_at' => now(),
            ]);
            $warehouse->table('store_reservation_events')->insertOrIgnore([
                'reservation_id' => $reservation->id,
                'event_key' => $eventKey,
                'event_type' => 'released_after_definitive_failure',
                'from_state' => 'held', 'to_state' => 'released', 'reason' => $reason,
                'actor_type' => 'shirazchip_reconciliation',
                'external_reference' => (string) $reservation->external_order_id,
                'created_at' => now(),
            ]);
            return true;
        }, 3);
    }
}
