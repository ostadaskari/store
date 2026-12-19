# Store reservation and warehouse fulfillment deployment

No migration or SQL file has been run, and the production scheduler has not been enabled. The changes below are prepared for controlled local verification and later deployment.

## Required database preparation

1. Inspect the live MegaBag database and confirm that `products`, `product_lots`, `stock_issues`, `stock_receipts`, and `project_products` use a transactional engine that supports row locks. The source SQL snapshots omit engine declarations, so this cannot be assumed from the repository.
2. Verify the live types and keys for product, lot, user, stock issue, and order references. The MegaBag SQL snapshots disagree and do not establish the live schema.
3. Review the existing MegaBag store-order schema script and the additional `C:\laragon\www\megabag\core\db\migrations\2026_12_13_store_payment_coordinator.sql`. Confirm that the live `uq_store_reservations_external_order` index exists before the second script is applied; it replaces that one-reservation-per-order constraint with a reservation-generation key. These files are manual SQL, not application migrations.
4. Apply the ShirazChip Laravel migrations only after confirming the `warehouse` connection reaches the same MegaBag database and both schemas are ready. Laravel's default connection and the warehouse connection do not form one atomic transaction.
5. Before enabling staff release, configure `STORE_COORDINATOR_URL` in the MegaBag PHP runtime to the local/internal ShirazChip base URL and configure `STORE_COORDINATOR_TOKEN` in both runtimes to the same high-entropy secret. ShirazChip reads the token through `services.store_coordinator.token`; MegaBag sends it only as a bearer token. Do not put it in a page or repository. If either value is missing, manual release fails closed.
6. Configure `STORE_RESERVATION_STALE_MINUTES` in the MegaBag PHP runtime if the default 60-minute triage threshold needs adjustment. This setting only changes which reservations are listed; it never triggers automatic release.
7. After applying the MegaBag SQL, old `payment_state='paid'` rows with `payment_decision_state='undecided'` will no longer be eligible for fulfillment. Verify each against ShirazChip and explicitly reconcile it before enabling the new fulfillment screen.
5. Deploy application code only after both schemas are ready. The Laravel warehouse availability query expects the reservation tables and `product_lots.display_lock` to exist.

## Scheduler

The Laravel schedule contains payment reconciliation and warehouse fulfillment synchronization commands, each scheduled every five minutes. Reconciliation also retries the decision Outbox. Stale holds are listed for staff; elapsed time alone never releases them. Production still needs an operating-system scheduler entry that runs Laravel's scheduler once per minute, for example:

```text
* * * * * cd /path/to/shirazchip && php artisan schedule:run >> /dev/null 2>&1
```

Use the production application path and PHP executable for the deployment. Ensure the scheduler runs under the application account and that its cache store supports the `withoutOverlapping` locks across all scheduler workers.

## Recovery and operational limits

- An expired online reservation remains active until Mellat gives a definitive result. Unknown, unavailable, pending, and unclassified outcomes are logged and retried.
- The code uses separate conservative allowlists for PayRequest rejection, callback failure, and VerifySettle failure codes. Confirm those classifications with the merchant's current Mellat documentation before production activation; any unclassified response retains the reservation.
- The current source only verifies a transaction through the existing `bpVerifySettleRequest` call. If no callback supplies a `SaleReferenceId`, no source-verified status inquiry is available; that hold therefore remains active for manual reconciliation.
- Payment decisions are serialized through the MegaBag `store_orders` row. ShirazChip commits its decision and Outbox before the warehouse transition; MegaBag writes a unique command event with the reservation transition in one InnoDB transaction. There is still no atomic transaction across the databases.
- The internal manual-release endpoint performs a Mellat Verify where the stored attempt identifiers permit it. An unknown/unavailable result can only proceed after manager/admin confirmation and a required reason. The resulting `manual_release` is audited; a later confirmed success creates a conflict and leaves fulfillment blocked.
- Payment success and failure callbacks, PayRequest final failures, reconciliation, and admin commercial status updates route through `StoreOrderCoordinator`. Direct public reservation confirm/release methods were removed.
- A failed warehouse call after the local decision/outbox commit is retried by `store-orders:reconcile-payments`. The same command retries recently committed orders that have no payment attempt and whose product-level reservation did not complete.
- Warehouse fulfillment commits locally first. `store-orders:sync-fulfillments` retries the ShirazChip fulfillment status update. Rows in `conflict` require review and can be returned to a retry state only after that conflict has been resolved.
- COD reservations are held without the online 30-minute deadline. The fulfillment screen currently blocks COD because the source does not establish whether fulfillment may proceed before payment collection or which event confirms collection.
- The authorized customer/operator quantity-reduction, refund, and paid-reservation cancellation workflow is not complete. Do not reduce or release paid quantities until it is implemented and synchronized with ShirazChip.
- Manual conflict resolution, replacement reservations after a late success, and actual refund processing remain human workflows; the new conflict list intentionally has no one-click resolution.
- The repository declares Laravel 13 in `composer.json`/`composer.lock`; verify that production PHP and deployment tooling match the checked-in dependency set even if the application has been described as Laravel 12.
- Confirm the merchant-authorized Mellat definitive response-code lists. Codes that the source does not classify as definitive remain uncertain and do not release inventory.
- The fulfillment screen can commit a partial physical fulfillment while retaining the exact remaining reservation. It does not expose a partial-agreement or partial-release action; reducing promised quantity and releasing it remains blocked until ShirazChip synchronization and refund coordination are implemented.
