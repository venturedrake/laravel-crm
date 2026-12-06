<?php

namespace VentureDrake\LaravelCrm\Support;

use VentureDrake\LaravelCrm\Models\XeroItem;

/**
 * The item code and description a CRM line sends to Xero.
 *
 * Only a code Xero already knows is sent: Xero rejects the whole document
 * for an item code it has no item for (INV-2316 was refused for ADM-179, a
 * CRM product code that was never synced). So a line sends its product's
 * synced Xero item code, and no code at all - a plain description line - when
 * the product has no Xero item. It used to fall back to the product's own
 * code.
 *
 * Variations are never pushed to Xero as items of their own. A line on a
 * variation uses the variation's code only when an item with that code has
 * already been synced from Xero; otherwise it uses the parent product's item.
 * The description carries the variation name either way.
 *
 * No Dcblogdev reference lives here - callers already sit inside an
 * XeroIntegration::connected() guard.
 */
class XeroLineItem
{
    public static function itemCode($line): ?string
    {
        $variationCode = $line->product_variation_id ? $line->productVariation?->code : null;

        if ($variationCode && XeroItem::where('code', $variationCode)->exists()) {
            return $variationCode;
        }

        return $line->product?->xeroItem?->code ?: null;
    }

    public static function description($line): string
    {
        return $line->displayName();
    }
}
