# Store reservation and warehouse fulfillment deployment

No schema changes or scheduler setup have been run from this session.

## Required database preparation

1. Inspect the live MegaBag database and confirm that `products`, `product_lots`, `stock_issues`, `stock_receipts`, and `project_products` use a transactional engine that supports row locks. The source SQL snapshots omit engine declarations, so this cannot be assumed from the repository.
2. Verify the live types and keys for product, lot, user, stock issue, and order references. The MegaBag SQL snapshots disagree and do not establish the live schema.
3. Review and apply `C:\laragon\www\megabag\core\db\migrations\2026_12_01_store_reservations_and_fulfillment.sql` manually to the intended MegaBag schema. This file is not an application migration and must not be executed before the live-schema preflight.
4. Apply the ShirazChip Laravel migrations only after confirming the `warehouse` connection reaches the same MegaBag database that was prepared in step 3. Laravel's default connection and the warehouse connection do not form one atomic transaction.
5. Deploy application code only after both schemas are ready. The Laravel warehouse availability query expects the reservation tables and `product_lots.display_lock` to exist.

## Scheduler

The Laravel schedule contains payment reconciliation and warehouse fulfillment synchronization commands, each scheduled every five minutes. Production still needs an operating-system scheduler entry that runs Laravel's scheduler once per minute, for example:

```text
* * * * * cd /path/to/shirazchip && php artisan schedule:run >> /dev/null 2>&1
```

Use the production application path and PHP executable for the deployment. Ensure the scheduler runs under the application account and that its cache store supports the `withoutOverlapping` locks across all scheduler workers.

## Recovery and operational limits

- An expired online reservation remains active until Mellat gives a definitive result. Unknown, unavailable, pending, and unclassified outcomes are logged and retried.
- The code uses separate conservative allowlists for PayRequest rejection, callback failure, and VerifySettle failure codes. Confirm those classifications with the merchant's current Mellat documentation before production activation; any unclassified response retains the reservation.
- The current source only verifies a transaction through the existing `bpVerifySettleRequest` call. If no callback supplies a `SaleReferenceId`, no source-verified status inquiry is available; that hold therefore remains active for manual reconciliation.
- Payment success is committed in ShirazChip before warehouse confirmation. A failed warehouse call is retried by `store-orders:reconcile-payments`. The same command retries recently committed orders that have no payment attempt and whose product-level reservation did not complete.
- Warehouse fulfillment commits locally first. `store-orders:sync-fulfillments` retries the ShirazChip fulfillment status update. Rows in `conflict` require review and can be returned to a retry state only after that conflict has been resolved.
- COD reservations are held without the online 30-minute deadline. The fulfillment screen currently blocks COD because the source does not establish whether fulfillment may proceed before payment collection or which event confirms collection.
- The authorized customer/operator quantity-reduction, refund, and paid-reservation cancellation workflow is not complete. Do not reduce or release paid quantities until it is implemented and synchronized with ShirazChip.
- The fulfillment screen can commit a partial physical fulfillment while retaining the exact remaining reservation. It does not expose a partial-agreement or partial-release action; reducing promised quantity and releasing it remains blocked until ShirazChip synchronization and refund coordination are implemented.
