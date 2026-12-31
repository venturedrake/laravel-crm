<?php

namespace VentureDrake\LaravelCrm\Http\Helpers\CheckAmount;

use VentureDrake\LaravelCrm\Models\InvoiceLine;
use VentureDrake\LaravelCrm\Support\LineAmount;
use VentureDrake\LaravelCrm\Support\Money;

/**
 * Half a cent - the smallest amount the stored integer cents can tell apart.
 */
const TOLERANCE = 0.5;

/**
 * Does a computed money value agree with the one stored on the record?
 *
 * Prices are integer cents and quantities are decimal(15,3), so a line of
 * 3.5 at $9.99 computes 3496.5 cents against a stored 3497 - the computed
 * value is rounded to the cent the same way the stored one was before the
 * two are compared. An exact `==` would put a red mismatch icon on every
 * fractional line and a "broken document" badge on the index.
 */
function matches(float $computed, $stored): bool
{
    return abs(round($computed) - (float) $stored) < TOLERANCE;
}

/**
 * A line's value in cents, rounded the way the stored one was.
 *
 * The form rounds each line to the cent before summing them into the
 * subtotal, so the check has to round per line too. Summing the raw
 * products and rounding once at the end accumulates the half-cent
 * remainders - two lines of 0.5 at $9.99 store 500 + 500 = 1000 but
 * compute 499.5 + 499.5 = 999, and the document reads as broken.
 *
 * $roundPrice also rounds the unit price to the currency first, as the form
 * does before it multiplies.
 */
function lineTotal($item, ?string $currency = null, bool $roundPrice = false): float
{
    $price = $roundPrice ? Money::roundStored((int) $item->price, $currency) : $item->price;

    return LineAmount::amountCents($price, $item->quantity, $currency);
}

/**
 * The ways a document's lines may have been priced, as lineTotal()'s
 * arguments after the item:
 *
 * - in its currency, from the unit price rounded to that currency. Only for a
 *   currency like JPY that has no cents, and only different for a price
 *   stored with a fraction, which the form charged at the rounded price: a
 *   line of 25 at 18.49 yen was saved as 450, not 462;
 * - in its currency, from the unit price as stored;
 * - to the cent, as a line was priced before amounts were rounded to a
 *   currency's smallest unit.
 *
 * @return array<int, array{0: string|null, 1?: bool}>
 */
function pricings($model): array
{
    $currency = $model->currency ?? null;

    if (! $currency) {
        return [[null]];
    }

    return Money::storedStep($currency) > 1
        ? [[$currency, true], [$currency], [null]]
        : [[$currency], [null]];
}

function subTotal($model): bool
{
    $items = \VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\getItems($model);

    foreach (pricings($model) as $pricing) {
        $total = 0;

        foreach ($items ?? [] as $item) {
            $total += lineTotal($item, ...$pricing);
        }

        if (matches($total, $model->subtotal)) {
            return true;
        }
    }

    $total = linesTotal($model, $items);

    return $total !== null && matches($total, $model->subtotal);
}

/**
 * The sum of the stored line amounts, when each one is right in one of the
 * ways it may have been priced - or null when any is not.
 *
 * The lines need not all have been priced the same way. Where one line of an
 * older yen quote was edited in 2.7.9, that line was priced from the rounded
 * price and the others were left as they were.
 */
function linesTotal($model, $items): ?float
{
    $total = 0.0;

    foreach ($items ?? [] as $item) {
        $priced = array_filter(pricings($model), fn ($pricing) => matches(lineTotal($item, ...$pricing), $item->amount));

        if (! $priced) {
            return null;
        }

        $total += $item->amount;
    }

    return $total;
}

function tax($model): bool
{
    $total = 0;

    foreach (\VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\getItems($model) as $item) {
        $total += $item->tax_amount;
    }

    return matches($total, $model->tax);
}

function total($model): bool
{
    $items = \VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\getItems($model);

    foreach (pricings($model) as $pricing) {
        $total = 0;

        foreach ($items ?? [] as $item) {
            $total += lineTotal($item, ...$pricing);
        }

        $total = $total - $model->discount + $model->tax + $model->adjustments;

        if (matches($total, $model->total)) {
            return true;
        }
    }

    $total = linesTotal($model, $items);

    return $total !== null && matches($total - $model->discount + $model->tax + $model->adjustments, $model->total);
}

function lineAmount($item): bool
{
    if ($item->price === null || $item->quantity === null || $item->amount === null) {
        return false;
    }

    foreach (pricings($item) as $pricing) {
        if (matches(lineTotal($item, ...$pricing), $item->amount)) {
            return true;
        }
    }

    // The invoice line that took the last of an order line bills exactly
    // what was left of it, which can be a cent off its own price x quantity.
    if ($item instanceof InvoiceLine && $item->order_product_id && $orderProduct = $item->orderProduct) {
        return matches(
            $orderProduct->invoiceLineCents($item->quantity, (int) $item->price, $item->tax_rate, $item->invoice_id)['amount'],
            $item->amount
        );
    }

    return false;
}

/**
 * The line items to check, off the eager-loaded relation where the caller
 * loaded one.
 *
 * subTotal() and total() are both called for every row of the quotes and orders
 * index pages, so querying here cost two round trips per row on top of whatever
 * else the row needed.
 */
function getItems($model)
{
    $relation = match (class_basename($model)) {
        'Quote' => 'quoteProducts',
        'Order' => 'orderProducts',
        default => null,
    };

    if ($relation === null) {
        return;
    }

    if ($model->relationLoaded($relation)) {
        return $model->getRelation($relation)->whereNotNull('product_id');
    }

    return $model->{$relation}()->whereNotNull('product_id')->get();
}
