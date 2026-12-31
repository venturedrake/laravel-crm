<?php

namespace VentureDrake\LaravelCrm\Support;

use Cknow\Money\Money as CknowMoney;
use Money\Currency;

class Money
{
    /**
     * Normalise a user supplied money value to a float.
     *
     * Money inputs are masked in the UI ($money) so they arrive as formatted
     * strings such as "$1,234.56" — arithmetic on those raises "A non-numeric
     * value encountered" (or a TypeError on an empty string) in PHP 8.
     */
    public static function toFloat($value): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }

        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        $cleaned = preg_replace('/[^0-9.\-]/', '', (string) $value);

        return is_numeric($cleaned) ? (float) $cleaned : 0.0;
    }

    /**
     * Normalise a user supplied money value to the integer representation
     * stored in the database: the amount x 100, whatever the currency.
     *
     * Given a currency, the amount is first rounded to what that currency can
     * hold, so 100.5 yen is stored as 10100 (101 yen) rather than 10050.
     */
    public static function toInteger($value, ?string $currency = null): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $amount = self::toFloat($value);

        // Only a currency with fewer than 2 decimals needs it: anything else
        // is stored to the cent exactly as before.
        if ($currency !== null && $currency !== '' && ($decimals = self::decimals($currency)) < 2) {
            $amount = round($amount, $decimals);
        }

        return (int) round($amount * 100);
    }

    /**
     * Whether an amount is one the currency can hold: 18.49 is not an amount
     * of yen. A line's unit price has to be, or the price stored and the
     * amount charged for it cannot agree.
     *
     * Only a currency with fewer than 2 decimals refuses anything. A blank
     * amount or currency has nothing to check, so it passes. So does one too
     * large to be stored: it has no fraction, and as an integer it would be an
     * error in PHP 8.5, where the caller expects an answer.
     */
    public static function fitsCurrency($value, ?string $currency): bool
    {
        if ($currency === null || $currency === '' || self::storedStep($currency) === 1) {
            return true;
        }

        if (abs(self::toFloat($value)) * 100 >= PHP_INT_MAX) {
            return true;
        }

        return self::toInteger($value, $currency) === self::toInteger($value);
    }

    /**
     * Whether two currency codes are the same currency. A blank one is a
     * record saved without its currency, which says nothing of a change, so
     * it counts as the same.
     */
    public static function sameCurrency(?string $a, ?string $b): bool
    {
        $a = strtoupper(trim((string) $a));
        $b = strtoupper(trim((string) $b));

        return $a === '' || $b === '' || $a === $b;
    }

    /**
     * The number of decimals (ISO 4217 minor units) a currency has: 0 for
     * JPY, 2 for USD, 3 for KWD. Defaults to the CRM currency, and falls back
     * to 2 for a code the currency list does not know.
     */
    public static function decimals(?string $currency = null): int
    {
        $code = strtoupper(trim((string) ($currency ?: self::crmCurrency())));

        if ($code === '') {
            return 2;
        }

        try {
            return CknowMoney::getCurrencies()->subunitFor(new Currency($code));
        } catch (\Throwable) {
            return 2;
        }
    }

    /**
     * Convert a stored amount (the amount x 100) to the currency's ISO minor
     * units, which is what a Money object reads an integer as.
     *
     * Every amount is stored x 100, but money(22000, 'JPY') reads 22000 as
     * 22000 yen (JPY has no minor unit) and money(22000, 'KWD') as 22.000
     * dinar (KWD has 3), so the stored value has to be rescaled first. In
     * integer maths, so nothing picks up float error.
     */
    public static function storedToMinor(int $stored, ?string $currency = null): int
    {
        $decimals = self::decimals($currency);

        if ($decimals >= 2) {
            return $stored * (10 ** ($decimals - 2));
        }

        $divisor = 10 ** (2 - $decimals);
        $whole = intdiv($stored, $divisor);
        $remainder = $stored % $divisor;

        // Half away from zero, as round() does.
        if (abs($remainder) * 2 >= $divisor) {
            $whole += $stored < 0 ? -1 : 1;
        }

        return $whole;
    }

    /**
     * Round a stored amount (the amount x 100) to the smallest step the
     * currency can show: a whole yen (100) for JPY, a cent (1) for USD.
     */
    public static function roundStored(int $stored, ?string $currency = null): int
    {
        $step = self::storedStep($currency);

        return $step === 1 ? $stored : self::storedToMinor($stored, $currency) * $step;
    }

    /**
     * The smallest stored amount (x 100) the currency can show: 100 for JPY,
     * 1 for USD and KWD.
     */
    public static function storedStep(?string $currency = null): int
    {
        return 10 ** max(0, 2 - self::decimals($currency));
    }

    /**
     * A Money object for a stored amount (the amount x 100), for display.
     *
     * Use this - or the crm_money() helper - rather than money() on a stored
     * amount, which reads it in the currency's minor units and so shows a
     * yen amount 100 times too big and a dinar amount 10 times too small.
     * With no currency, money()'s own default currency is used.
     */
    public static function format($stored, $currency = null): CknowMoney
    {
        $currency = $currency ?: CknowMoney::getDefaultCurrency();

        if ($currency instanceof Currency) {
            $currency = $currency->getCode();
        }

        $stored = $stored === null || $stored === '' ? 0 : (int) round((float) $stored);

        return money(self::storedToMinor($stored, $currency), $currency);
    }

    /**
     * The currency picked in CRM General Settings, falling back to the
     * package config. Use this rather than a model's `currency` attribute
     * for records (such as organizations) that have no currency column.
     */
    public static function crmCurrency(): string
    {
        return (string) app('laravel-crm.settings')->get('currency', config('laravel-crm.currency', 'USD'));
    }

    /**
     * The display symbol for a currency in the current locale, e.g. "A$" for
     * AUD or "€" for EUR. Defaults to the CRM currency. Falls back to the ISO
     * code when intl is unavailable or has no symbol for the code.
     */
    public static function currencySymbol(?string $currency = null): string
    {
        $code = strtoupper($currency ?: self::crmCurrency());

        if (! class_exists(\NumberFormatter::class)) {
            return $code;
        }

        $formatter = new \NumberFormatter(app()->getLocale().'@currency='.$code, \NumberFormatter::CURRENCY);
        $symbol = $formatter->getSymbol(\NumberFormatter::CURRENCY_SYMBOL);

        return is_string($symbol) && $symbol !== '' ? $symbol : $code;
    }
}
