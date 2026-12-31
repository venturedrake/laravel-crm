<?php

namespace VentureDrake\LaravelCrm\Http\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use VentureDrake\LaravelCrm\Support\Money;

/**
 * Reject a unit price the document currency cannot hold, such as 18.49 yen.
 *
 * Stored as typed but charged at the rounded price, such a line no longer
 * matched its own amount, and the quote could not be sent or accepted. Only
 * currencies with no decimals are affected. A blank price passes, and so does
 * one that is not a number or string at all: the format rules report those.
 */
class CurrencyPrecision implements ValidationRule
{
    /**
     * @param  string|null  $carriedOverFrom  the currency of the document the prices come from, when
     *                                        they cannot be edited: the way out is to change it back
     */
    public function __construct(protected ?string $currency, protected ?string $carriedOverFrom = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_scalar($value) && ! Money::fitsCurrency($value, $this->currency)) {
            $fail(static::message($this->currency, $this->carriedOverFrom));
        }
    }

    public static function message(?string $currency, ?string $carriedOverFrom = null): string
    {
        if ($carriedOverFrom) {
            return ucfirst(__('laravel-crm::lang.currency_has_no_decimals_carried_over', [
                'currency' => strtoupper((string) $currency),
                'source' => strtoupper($carriedOverFrom),
            ]));
        }

        return ucfirst(__('laravel-crm::lang.currency_has_no_decimals', [
            'currency' => strtoupper((string) $currency),
        ]));
    }
}
