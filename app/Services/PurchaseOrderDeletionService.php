<?php

namespace App\Services;

use App\Models\ProductLedger;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\SupplierLedger;
use App\Models\SupplierLedgerItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PurchaseOrderDeletionService
{
    /**
     * Permanently delete Purchase Orders and every inventory/supplier-ledger row
     * created by them, including linked Purchase Returns.
     *
     * Product-ledger balances are adjusted by the removed movement instead of
     * rebuilding the whole product history from zero. Some installations have
     * opening/adjustment rows with quantity_in = quantity_out = 0 but a real
     * balance_stock value; a zero-based rebuild would erase those balances.
     *
     * The caller is responsible for opening the purchase/ledger/masterlist
     * transactions so the whole operation can be rolled back as one unit.
     */
    public function deletePurchaseOrders(iterable $purchaseOrders, ?iterable $purchaseReturns = null): array
    {
        $orderIds = collect($purchaseOrders)
            ->map(fn ($order) => $order instanceof PurchaseOrder ? (int) $order->id : (int) $order)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        if ($orderIds->isEmpty()) {
            return $this->emptyResult();
        }

        $orders = PurchaseOrder::query()
            ->with(['items', 'supplier'])
            ->whereIn('id', $orderIds->all())
            ->lockForUpdate()
            ->get();

        if ($orders->isEmpty()) {
            return $this->emptyResult();
        }

        $orderIds = $orders->pluck('id')->map(fn ($id) => (int) $id)->values();

        $returns = $purchaseReturns !== null
            ? PurchaseReturn::query()
                ->whereIn('id', collect($purchaseReturns)->map(fn ($return) => (int) ($return->id ?? $return))->filter()->all())
                ->lockForUpdate()
                ->get()
            : PurchaseReturn::query()
                ->whereIn('po_id', $orderIds->all())
                ->lockForUpdate()
                ->get();

        $returns = $returns->filter(fn (PurchaseReturn $return) => $orderIds->contains((int) $return->po_id))->values();

        $poItems = $orders->flatMap(fn (PurchaseOrder $order) => $order->items);
        $poItemIds = $poItems->pluck('id')->map(fn ($id) => (int) $id)->filter()->unique()->values();
        $returnIds = $returns->pluck('id')->map(fn ($id) => (int) $id)->filter()->unique()->values();

        $returnItemCount = $returnIds->isEmpty()
            ? 0
            : (int) DB::connection('purchase')->table('purchase_return_items')->whereIn('purchase_return_id', $returnIds->all())->count();

        $affectedProductIds = $poItems->pluck('product_id')
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        $legacyIdentifiers = $this->legacyIdentifiers($orders);

        // Remove the supplier-ledger side first. Child rows are physically
        // deleted before their parent ledgers to keep foreign keys safe.
        $supplierLedgerQuery = SupplierLedger::query()
            ->where(function ($query) use ($orderIds, $orders, $legacyIdentifiers) {
                $query->whereIn('source_purchase_order_id', $orderIds->all());

                foreach ($orders as $order) {
                    $identifiers = $legacyIdentifiers[(int) $order->id] ?? [];
                    if ($identifiers === []) {
                        continue;
                    }

                    $query->orWhere(function ($legacy) use ($order, $identifiers) {
                        $legacy->where('supplier_id', (int) $order->supplier_id)
                            ->where('module_type', 'Purchase Order')
                            ->where(function ($identity) use ($identifiers) {
                                $identity->whereIn('transaction_code', $identifiers)
                                    ->orWhereIn('reference_no', $identifiers);
                            });
                    });
                }
            })
            ->lockForUpdate()
            ->get();

        $supplierLedgerIds = $supplierLedgerQuery->pluck('id')->map(fn ($id) => (int) $id)->values();

        $supplierLedgerItemCount = 0;
        if ($supplierLedgerIds->isNotEmpty() || $poItemIds->isNotEmpty()) {
            $supplierItemQuery = SupplierLedgerItem::query()
                ->where(function ($query) use ($supplierLedgerIds, $poItemIds) {
                    if ($supplierLedgerIds->isNotEmpty()) {
                        $query->whereIn('supplier_ledger_id', $supplierLedgerIds->all());
                    }

                    if ($poItemIds->isNotEmpty()) {
                        $method = $supplierLedgerIds->isNotEmpty() ? 'orWhereIn' : 'whereIn';
                        $query->{$method}('source_purchase_order_item_id', $poItemIds->all());
                    }
                });

            $supplierLedgerItemCount = $supplierItemQuery->count();
            $supplierItemQuery->delete();
        }

        $deletedSupplierLedgers = $supplierLedgerIds->isEmpty()
            ? 0
            : SupplierLedger::query()->whereIn('id', $supplierLedgerIds->all())->delete();

        // Purchase Returns own separate product-ledger and supplier-ledger rows.
        $returnSupplierLedgerIds = collect();
        $returnLedgerCount = 0;

        foreach ($returns as $return) {
            $return->loadMissing('items');
            $returnItemIds = $return->items->pluck('id')->map(fn ($id) => (int) $id)->filter()->values();

            $returnSupplierLedgers = SupplierLedger::query()
                ->where('supplier_id', (int) $return->supplier_id)
                ->where('module_type', 'Purchase Return')
                ->where(function ($query) use ($return) {
                    $query->where('transaction_code', (string) $return->return_number)
                        ->orWhere('reference_no', (string) $return->return_number);
                })
                ->lockForUpdate()
                ->get();

            $returnSupplierLedgerIds = $returnSupplierLedgerIds->merge($returnSupplierLedgers->pluck('id'));
            $returnLedgerCount += (int) ProductLedger::query()
                ->where('source_type', 'purchase_return')
                ->where('source_id', (int) $return->id)
                ->count();

            $returnProductIds = app(PurchaseReturnProductLedgerService::class)->deleteForReturn($return);
            $affectedProductIds = $affectedProductIds->merge($returnProductIds);

            if ($returnItemIds->isNotEmpty()) {
                DB::connection('purchase')->table('purchase_return_items')
                    ->whereIn('id', $returnItemIds->all())
                    ->delete();
            }

            $return->delete();
        }

        $returnSupplierLedgerIds = $returnSupplierLedgerIds->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($returnSupplierLedgerIds->isNotEmpty()) {
            SupplierLedgerItem::query()
                ->whereIn('supplier_ledger_id', $returnSupplierLedgerIds->all())
                ->delete();
            SupplierLedger::query()
                ->whereIn('id', $returnSupplierLedgerIds->all())
                ->delete();
        }

        // Remove the Purchase Order product-ledger movements. Each removed row
        // shifts every later row by the removed net quantity, preserving the
        // existing opening/adjustment balances.
        $poLedgerQuery = ProductLedger::query()
            ->where(function ($query) use ($orderIds, $poItemIds, $orders, $legacyIdentifiers) {
                $query->where(function ($source) use ($orderIds) {
                    $source->whereIn('source_type', ['purchase_order', 'purchase-order'])
                        ->whereIn('source_id', $orderIds->all());
                });

                if ($poItemIds->isNotEmpty()) {
                    $query->orWhere(function ($itemSource) use ($poItemIds) {
                        $itemSource->whereIn('source_type', ['purchase_order', 'purchase-order'])
                            ->whereIn('source_item_id', $poItemIds->all());
                    });
                }

                $keys = $this->idempotencyKeys($orders);
                if ($keys !== []) {
                    $query->orWhereIn('idempotency_key', $keys);
                }

                foreach ($orders as $order) {
                    $identifiers = $legacyIdentifiers[(int) $order->id] ?? [];
                    if ($identifiers === []) {
                        continue;
                    }

                    $query->orWhere(function ($legacy) use ($order, $identifiers) {
                        $legacy->where('supplier_id', (int) $order->supplier_id)
                            ->where('transaction_type', 'IN')
                            ->where(function ($identity) use ($identifiers) {
                                $identity->whereIn('transaction_number', $identifiers)
                                    ->orWhereIn('reference_number', $identifiers);
                            })
                            ->where('remarks', 'like', '%Purchase Order%')
                            ->where(function ($source) {
                                $source->whereNull('source_id')->orWhere('source_id', 0);
                            });
                    });
                }
            })
            ->orderBy('date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $poLedgerCount = $poLedgerQuery->count();

        foreach ($poLedgerQuery as $ledger) {
            $netQuantity = (int) $ledger->quantity_in - (int) $ledger->quantity_out;

            if ($netQuantity !== 0) {
                $this->shiftBalancesAfter(
                    (int) $ledger->product_id,
                    $ledger->date,
                    (int) $ledger->id,
                    -$netQuantity
                );
            }

            $ledger->delete();
        }

        if ($poItemIds->isNotEmpty()) {
            DB::connection('purchase')->table('purchase_order_items')
                ->whereIn('id', $poItemIds->all())
                ->delete();
        }

        $deletedOrders = PurchaseOrder::query()
            ->whereIn('id', $orderIds->all())
            ->delete();

        $affectedProductIds = $affectedProductIds->map(fn ($id) => (int) $id)->filter()->unique()->values();
        $this->syncOnHand($affectedProductIds);

        return [
            'purchase_orders' => (int) $deletedOrders,
            'purchase_order_items' => $poItemIds->count(),
            'purchase_returns' => $returnIds->count(),
            'purchase_return_items' => $returnItemCount,
            'product_ledgers' => $poLedgerCount + $returnLedgerCount,
            'supplier_ledgers' => (int) $deletedSupplierLedgers + $returnSupplierLedgerIds->count(),
            'supplier_ledger_items' => $supplierLedgerItemCount,
            'affected_product_ids' => $affectedProductIds->all(),
        ];
    }

    private function shiftBalancesAfter(int $productId, mixed $date, int $ledgerId, int $delta): void
    {
        if ($productId <= 0 || $delta === 0) {
            return;
        }

        $date = $date instanceof \DateTimeInterface
            ? $date->format('Y-m-d')
            : substr((string) $date, 0, 10);

        ProductLedger::query()
            ->where('product_id', $productId)
            ->where(function ($query) use ($date, $ledgerId) {
                $query->where('date', '>', $date)
                    ->orWhere(function ($sameDate) use ($date, $ledgerId) {
                        $sameDate->where('date', $date)->where('id', '>', $ledgerId);
                    });
            })
            ->update([
                'balance_stock' => DB::raw('balance_stock + (' . (int) $delta . ')'),
                'updated_at' => now(),
            ]);
    }

    private function syncOnHand(Collection $productIds): void
    {
        foreach ($productIds as $productId) {
            $latestBalance = ProductLedger::query()
                ->where('product_id', (int) $productId)
                ->orderByDesc('date')
                ->orderByRaw("COALESCE(created_at, '1970-01-01 00:00:00') DESC")
                ->orderByDesc('id')
                ->value('balance_stock');

            DB::connection('masterlist')
                ->table('products')
                ->where('id', (int) $productId)
                ->update([
                    'on_hand' => (int) ($latestBalance ?? 0),
                    'updated_at' => now(),
                ]);
        }

        ProductStockSyncService::clearProductMasterStatsCache();
        ShopeeStockSyncService::queueProducts($productIds->all(), 'purchase_order_delete');
    }

    private function legacyIdentifiers(Collection $orders): array
    {
        $identifiers = [];

        foreach ($orders as $order) {
            $identifiers[(int) $order->id] = collect([
                $order->po_number,
                $order->supplier_invoice_number,
                $order->receiving_number,
                $order->reference_number,
            ])
                ->map(fn ($value) => trim((string) $value))
                ->filter(fn ($value) => $value !== '')
                ->unique()
                ->values()
                ->all();
        }

        return $identifiers;
    }

    private function idempotencyKeys(Collection $orders): array
    {
        return $orders->flatMap(function (PurchaseOrder $order) {
            return $order->items->map(
                fn ($item) => 'purchase_order:' . $order->id . ':item:' . $item->id
            );
        })->values()->all();
    }

    private function emptyResult(): array
    {
        return [
            'purchase_orders' => 0,
            'purchase_order_items' => 0,
            'purchase_returns' => 0,
            'purchase_return_items' => 0,
            'product_ledgers' => 0,
            'supplier_ledgers' => 0,
            'supplier_ledger_items' => 0,
            'affected_product_ids' => [],
        ];
    }
}
