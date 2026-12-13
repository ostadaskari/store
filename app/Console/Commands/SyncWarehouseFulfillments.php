<?php

namespace App\Console\Commands;

use App\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class SyncWarehouseFulfillments extends Command
{
    protected $signature = 'store-orders:sync-fulfillments';
    protected $description = 'Retry synchronization of committed MegaBag store-order fulfillment to ShirazChip.';

    public function handle(): int
    {
        DB::connection('warehouse')->table('store_orders')
            ->whereIn('order_state', ['fulfilled', 'partially_fulfilled'])
            ->whereNotIn('laravel_sync_state', ['synced', 'conflict'])
            ->orderBy('id')
            ->chunkById(100, function ($warehouseOrders): void {
                foreach ($warehouseOrders as $warehouseOrder) $this->syncOne($warehouseOrder);
            });

        return self::SUCCESS;
    }

    private function syncOne(object $warehouseOrder): void
    {
        $result = 'synced';
        $error = null;
        $orderId = (int) $warehouseOrder->external_order_id;

        try {
            DB::transaction(function () use ($warehouseOrder, $orderId): void {
                $order = Order::whereKey($orderId)->lockForUpdate()->first();
                if (!$order) throw new \DomainException('The matching ShirazChip order does not exist; manual reconciliation is required.');
                if (in_array(strtolower((string) $order->status), ['cancelled', 'canceled', 'refunded', 'deleted'], true)) {
                    throw new \DomainException('The ShirazChip order is canceled or refunded; manual reconciliation is required.');
                }

                $order->warehouse_fulfillment_state = $warehouseOrder->order_state;
                $order->warehouse_fulfilled_at = $warehouseOrder->fulfilled_at;
                $order->save();
            });
        } catch (\DomainException $exception) {
            $result = 'conflict';
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            $result = 'retry';
            $error = mb_substr($exception->getMessage(), 0, 4000);
        }

        try {
            DB::connection('warehouse')->table('store_orders')->where('id', $warehouseOrder->id)->update([
                'laravel_sync_state' => $result === 'synced' ? 'synced' : $result,
                'last_sync_error' => $error ? mb_substr($error, 0, 1000) : null,
                'last_synced_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            // A successful Laravel update is idempotent; if this warehouse write fails,
            // the next scheduler pass repeats it and then records the sync state.
            $result = 'retry';
            $error = mb_substr($exception->getMessage(), 0, 4000);
        }

        DB::table('warehouse_fulfillment_sync_logs')->insert([
            'order_id' => $orderId,
            'external_order_id' => $orderId,
            'result' => $result,
            'error' => $error,
            'attempted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
