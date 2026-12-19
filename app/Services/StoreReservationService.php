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

        $baseKey = $idempotencyKey ?: 'shirazchip:order:' . $order->id;
        $key = $baseKey;
        $warehouse = DB::connection('warehouse');

        return $warehouse->transaction(function () use ($order, $items, $key, $warehouse) {
            $storeOrder = StoreOrder::where('external_order_id', $order->id)->lockForUpdate()->first();
            if (!$storeOrder) {
                $storeOrder = StoreOrder::create([
                    'external_order_id' => $order->id,
                    'order_number' => (string) $order->order_number,
                    'customer_name' => trim((string) $order->first_name . ' ' . (string) $order->last_name),
                    'payment_method' => (string) $order->payment_method,
                    'payment_state' => $order->payment_decision_state === 'conflict' ? 'conflict' : ($order->payment_method === 'cash' ? 'unpaid_cod' : 'pending'),
                    'order_state' => $order->payment_decision_state === 'conflict' ? 'payment_conflict' : (string) $order->status,
                    'original_total' => $order->total_amount,
                    'last_synced_at' => now(),
                ]);
            } else {
                $storeOrder->payment_method = (string) $order->payment_method;
                $storeOrder->customer_name = trim((string) $order->first_name . ' ' . (string) $order->last_name);
                $storeOrder->payment_state = $storeOrder->payment_decision_state === 'conflict'
                    ? 'conflict'
                    : ($order->payment_method === 'cash' ? 'unpaid_cod' : ($order->is_payment ? 'paid' : 'pending'));
                $storeOrder->order_state = $storeOrder->payment_decision_state === 'conflict' ? 'payment_conflict' : (string) $order->status;
                $storeOrder->original_total = $order->total_amount;
                $storeOrder->last_synced_at = now();
                $storeOrder->save();
            }

            $active = StoreReservation::where('store_order_id', $storeOrder->id)
                ->whereIn('state', ['held', 'paid', 'partially_fulfilled', 'cod_held'])
                ->orderByDesc('generation')->lockForUpdate()->first();
            if ($active) return $active;
            $existing = StoreReservation::where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing && !in_array($existing->state, ['released', 'canceled'], true)) return $existing;
            $generation = ((int) StoreReservation::where('store_order_id', $storeOrder->id)->max('generation')) + 1;
            if ($existing) $key = mb_substr($baseKey . ':generation:' . $generation, 0, 191);

            $productIds = $items->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->sort()->values();
            // This row lock is the serialization point shared with all stock writers.
            $lockedIds = $warehouse->table('products')->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (count($lockedIds) !== $productIds->count()) throw new RuntimeException('One or more ordered warehouse products no longer exist.');

            $reservation = StoreReservation::create([
                'store_order_id' => $storeOrder->id,
                'external_order_id' => $order->id,
                'generation' => $generation,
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

}
