Hi,

Here's purchase order {{ $purchaseOrder->purchase_order_id }} for {{ crm_money($purchaseOrder->total, $purchaseOrder->currency) }}.

If you have any questions, please let us know.

Thanks,
{{ \VentureDrake\LaravelCrm\Models\Setting::where('name', 'organization_name')->first()->value }}
@if($purchaseOrder->terms)
    
Terms
{{ $purchaseOrder->terms }}
@endif   