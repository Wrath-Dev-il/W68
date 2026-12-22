<?php

namespace App\Support;

class SalesReturnAmountCalculator
{
    /**
     * Resolve an item's editable gross subtotal and compute net amounts after
     * line-item discount and header-level additional discount.
     *
     * @param  array<string, mixed>  $item
     * @return array{
     *   qty: int,
     *   good_items: int,
     *   unit_price: float,
     *   discount: float,
     *   gross_subtotal: float,
     *   after_item_discount: float,
     *   return_amount: float
     * }
     */
    public static function calculateLine(array $item, float $additionalDiscountPercent = 0.0): array
    {
        $qty = max(0, (int) ($item['qty'] ?? $item['quantity'] ?? 0));
        $goodItems = min($qty, max(0, (int) ($item['good_items'] ?? $item['good_qty'] ?? 0)));
        $unitPrice = max(0.0, (float) ($item['unit_price'] ?? 0));
        $discount = max(0.0, min(100.0, (float) ($item['discount'] ?? 0)));
        $addlDiscount = max(0.0, min(100.0, $additionalDiscountPercent));

        if (array_key_exists('gross_subtotal', $item) && $item['gross_subtotal'] !== null && $item['gross_subtotal'] !== '') {
            $grossSubtotal = max(0.0, (float) $item['gross_subtotal']);
        } elseif (array_key_exists('subtotal', $item) && $item['subtotal'] !== null && $item['subtotal'] !== '') {
            $grossSubtotal = max(0.0, (float) $item['subtotal']);
        } else {
            $grossSubtotal = max(0.0, $qty * $unitPrice);
        }

        $grossSubtotal = round($grossSubtotal, 2);
        $afterItemDiscount = round($grossSubtotal * (1 - $discount / 100), 2);
        $returnAmount = round($afterItemDiscount * (1 - $addlDiscount / 100), 2);

        return [
            'qty' => $qty,
            'good_items' => $goodItems,
            'unit_price' => $unitPrice,
            'discount' => $discount,
            'gross_subtotal' => $grossSubtotal,
            'after_item_discount' => $afterItemDiscount,
            'return_amount' => $returnAmount,
        ];
    }

    /**
     * Compute return header totals from calculated line items.
     *
     * @param  iterable<int, array<string, mixed>>  $lines
     * @return array{
     *   total_items: int,
     *   subtotal: float,
     *   additional_discount_percent: float,
     *   additional_discount_amount: float,
     *   total_amount: float
     * }
     */
    public static function summarizeHeader(iterable $lines, float $additionalDiscountPercent = 0.0): array
    {
        $addlDiscount = max(0.0, min(100.0, $additionalDiscountPercent));
        $totalItems = 0;
        $subtotal = 0.0;
        $totalAmount = 0.0;

        foreach ($lines as $line) {
            $totalItems += (int) ($line['qty'] ?? 0);
            $subtotal += (float) ($line['after_item_discount'] ?? 0);
            $totalAmount += (float) ($line['return_amount'] ?? 0);
        }

        $subtotal = round($subtotal, 2);
        $totalAmount = round($totalAmount, 2);
        $addlDiscountAmount = max(0.0, round($subtotal - $totalAmount, 2));

        return [
            'total_items' => $totalItems,
            'subtotal' => $subtotal,
            'additional_discount_percent' => $addlDiscount,
            'additional_discount_amount' => $addlDiscountAmount,
            'total_amount' => $totalAmount,
        ];
    }
}
