<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use VentureDrake\LaravelCrm\Support\Money;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;
use VentureDrake\LaravelCrm\Traits\HasDecimalQuantity;
use VentureDrake\LaravelCrm\Traits\HasProductLineName;

class InvoiceLine extends Model
{
    use BelongsToTeams;
    use HasDecimalQuantity;
    use HasProductLineName;
    use SoftDeletes;

    protected $guarded = ['id'];

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'invoice_lines';
    }

    public function setPriceAttribute($value)
    {
        $this->attributes['price'] = Money::toInteger($value);
    }

    public function setTaxAmountAttribute($value)
    {
        $this->attributes['tax_amount'] = Money::toInteger($value);
    }

    public function setAmountAttribute($value)
    {
        $this->attributes['amount'] = Money::toInteger($value);
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function orderProduct()
    {
        return $this->belongsTo(OrderProduct::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function productVariation()
    {
        return $this->belongsTo(ProductVariation::class)->withTrashed();
    }

    /**
     * Whether a unit price sent in $currency is the one this line was saved
     * at. In the line's own currency they are compared as it can hold them:
     * a yen line saved at 18.49 comes back from the form at 18. In another
     * currency they have to be the same to the cent, or 18.49 dollars would
     * pass for 18 yen.
     */
    public function isPricedAt($unitPrice, ?string $currency): bool
    {
        $saved = (int) $this->getRawOriginal('price');

        return Money::sameCurrency($this->currency, $currency)
            ? Money::toInteger($unitPrice, $currency) === Money::toInteger($saved / 100, $currency)
            : Money::toInteger($unitPrice) === $saved;
    }
}
