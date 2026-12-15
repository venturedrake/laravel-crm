<?php

namespace VentureDrake\LaravelCrm\Support;

/**
 * A line's amount and tax, in integer cents.
 *
 * The form, the services and the CheckAmount helpers all price a line, and
 * they used to do it three different ways. The form multiplied float dollars
 * and rounded to 2dp, so 333.33 x 2.5 - exactly 83332.5 cents - came out as
 * 833.32 (the float product is 833.3249999...), while the check rounded the
 * same line half-up to 83333 and flagged the quote as broken.
 *
 * Here the quantity is scaled to its stored thousandths first, so the product
 * is an exact integer and a half-cent boundary rounds half-up every time.
 *
 * Given the document's currency, each figure is also rounded to the smallest
 * amount that currency has - a whole yen for JPY - so a yen line never
 * carries a fraction of a yen the display cannot show.
 */
class LineAmount
{
    /**
     * Price (in cents) times quantity, rounded to the cent - or, given a
     * currency, to that currency's smallest unit.
     */
    public static function amountCents($priceCents, $quantity, ?string $currency = null): int
    {
        $quantityThousandths = (int) round(Quantity::toFloat($quantity) * 1000);

        return self::roundTo(((float) $priceCents * $quantityThousandths) / 1000, $currency);
    }

    /**
     * Tax on a line amount (in cents), rounded to the cent.
     *
     * The inner round to 6dp strips the float error a fractional rate picks
     * up, so a result that is really on the half cent is not read as a hair
     * below it.
     */
    public static function taxCents(int $amountCents, $rate, ?string $currency = null): int
    {
        return self::roundTo(round($amountCents * (float) $rate / 100, 6), $currency);
    }

    /**
     * Amount and tax in cents for a line typed into the form, where the unit
     * price arrives in dollars and possibly masked ("1,200.00").
     *
     * @return array{amount: int, tax: int}
     */
    public static function forForm($unitPrice, $quantity, $rate, ?string $currency = null): array
    {
        $amount = self::amountCents(Money::toInteger($unitPrice, $currency) ?? 0, $quantity, $currency);

        return [
            'amount' => $amount,
            'tax' => self::taxCents($amount, $rate ?? 0, $currency),
        ];
    }

    /**
     * Round an exact amount in cents, half-up, to the cent - or to the
     * currency's smallest unit (100 cents for JPY) in one step, so a value
     * just under a half yen is not pushed over it by rounding to the cent
     * first.
     */
    private static function roundTo(float $cents, ?string $currency): int
    {
        $step = $currency === null || $currency === '' ? 1 : Money::storedStep($currency);

        return (int) (round($cents / $step) * $step);
    }
}
