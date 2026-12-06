<?php

/*
 * A new invoice or purchase order is saved only if Xero accepts it.
 *
 * INV-2316 (6 Dec 2026): Xero rejected an invoice for an item code it did not
 * know. The push ran after the commit and its `catch (Exception $e)` named an
 * unimported `VentureDrake\LaravelCrm\Services\Exception`, so Xero's error
 * escaped after the invoice was saved. The form said "Unable to save" for a
 * saved invoice, and saving again made a duplicate.
 *
 * The push is now the last step of the save transaction. A failure of any
 * kind rolls back everything the save made - the document, its lines, a new
 * contact, custom field values - and leaves the Xero mirror table empty.
 */

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Exceptions\XeroPushFailed;
use VentureDrake\LaravelCrm\Livewire\Invoices\InvoiceCreate;
use VentureDrake\LaravelCrm\Livewire\PurchaseOrders\PurchaseOrderCreate;
use VentureDrake\LaravelCrm\Models\Field;
use VentureDrake\LaravelCrm\Models\FieldModel;
use VentureDrake\LaravelCrm\Models\FieldValue;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\InvoiceLine;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\PurchaseOrder;
use VentureDrake\LaravelCrm\Models\PurchaseOrderLine;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\XeroContact;
use VentureDrake\LaravelCrm\Models\XeroInvoice;
use VentureDrake\LaravelCrm\Models\XeroItem;
use VentureDrake\LaravelCrm\Models\XeroPurchaseOrder;
use VentureDrake\LaravelCrm\Services\InvoiceService;
use VentureDrake\LaravelCrm\Services\PurchaseOrderService;

/**
 * Stands in for the Xero facade. Records every call, and creates documents
 * unless told to throw.
 */
class RecordingXero
{
    /** @var array<int, array{0: string, 1: mixed, 2?: mixed}> */
    public array $calls = [];

    public ?Throwable $createFailure = null;

    public ?Throwable $voidFailure = null;

    public function __construct(public bool $connected = true) {}

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function invoices(): static
    {
        return $this;
    }

    /** Xero::invoices()->store(): returns body.Invoices[0]. */
    public function store(array $payload): array
    {
        $this->calls[] = ['invoices.store', $payload];

        if ($this->createFailure) {
            throw $this->createFailure;
        }

        return [
            'InvoiceID' => 'xero-invoice-1',
            'Type' => 'ACCREC',
            'InvoiceNumber' => 'INV-0001',
            'Reference' => $payload['Reference'] ?? null,
            'Status' => 'AUTHORISED',
        ];
    }

    /** Xero::invoices()->update(): POSTs invoices/{id}. */
    public function update(string $id, array $data): array
    {
        $this->calls[] = ['invoices.update', $id, $data];

        if ($this->voidFailure) {
            throw $this->voidFailure;
        }

        return ['InvoiceID' => $id] + $data;
    }

    /** Xero::post(): returns ['body' => ..., 'headers' => ...]. */
    public function post(string $url, array $data): array
    {
        $this->calls[] = ['post', $url, $data];

        if ($url === 'PurchaseOrders') {
            if ($this->createFailure) {
                throw $this->createFailure;
            }

            return ['body' => ['PurchaseOrders' => [[
                'PurchaseOrderID' => 'xero-po-1',
                'Type' => 'PURCHASEORDER',
                'PurchaseOrderNumber' => 'PO-0001',
                'Reference' => $data['Reference'] ?? null,
                'Status' => 'AUTHORISED',
            ]]], 'headers' => []];
        }

        if ($this->voidFailure) {
            throw $this->voidFailure;
        }

        return ['body' => [], 'headers' => []];
    }

    public function __call($name, $args)
    {
        $this->calls[] = [$name, $args];

        return null;
    }

    /** What the Xero package throws for a 400: Xero's JSON body as the message. */
    public static function rejection(string ...$messages): Exception
    {
        return new Exception(json_encode([
            'ErrorNumber' => 10,
            'Type' => 'ValidationException',
            'Message' => 'A validation exception occurred',
            'Elements' => [[
                'ValidationErrors' => array_map(fn ($message) => ['Message' => $message], $messages),
            ]],
        ]));
    }
}

class XeroPushInvoiceCreate extends InvoiceCreate
{
    public function render()
    {
        return '<div></div>';
    }
}

class XeroPushPurchaseOrderCreate extends PurchaseOrderCreate
{
    public function render()
    {
        return '<div></div>';
    }
}

function fakeXero(bool $connected = true): RecordingXero
{
    $xero = new RecordingXero($connected);

    app()->instance('xero', $xero);
    Facade::clearResolvedInstance('xero');

    return $xero;
}

beforeEach(function () {
    $this->actingAsUserWithPermissions([
        'view crm invoices', 'create crm invoices',
        'view crm purchase orders', 'create crm purchase orders',
    ]);

    Setting::updateOrCreate(['name' => 'currency'], ['value' => 'USD']);
    app('laravel-crm.settings')->forgetCache();

    foreach ([Invoice::class, PurchaseOrder::class] as $model) {
        Pipeline::create(['external_id' => Str::uuid()->toString(), 'name' => class_basename($model), 'model' => $model])
            ->pipelineStages()->create(['external_id' => Str::uuid()->toString(), 'name' => 'Draft', 'order' => 0]);
    }

    $this->linked = Organization::create(['name' => 'Linked Co']);
    XeroContact::create(['organization_id' => $this->linked->id, 'contact_id' => 'xero-contact-1', 'name' => 'Linked Co']);
    $this->unlinked = Organization::create(['name' => 'Unlinked Co']);

    // ADM-179 is the CRM's own code; Xero has no item for it.
    $this->adminFee = Product::create(['name' => 'Admin fee', 'code' => 'ADM-179']);
    $this->widget = Product::create(['name' => 'Widget', 'code' => 'WID']);
    XeroItem::create(['product_id' => $this->widget->id, 'code' => 'XERO-WID']);

    $this->projectCode = Field::create(['external_id' => Str::uuid()->toString(), 'name' => 'Project Code', 'type' => 'text']);
    foreach ([Invoice::class, PurchaseOrder::class] as $model) {
        FieldModel::create(['external_id' => Str::uuid()->toString(), 'field_id' => $this->projectCode->id, 'model' => $model]);
    }

    $this->xero = fakeXero();
});

function xeroLine(Product $product, array $overrides = []): array
{
    return array_merge([
        'id' => $product->id, 'quantity' => 1, 'unit_price' => '10.00', 'amount' => '10.00', 'tax_amount' => '0', 'comments' => null,
    ], $overrides);
}

function createInvoice(?Organization $organization, array $lines): Invoice
{
    return app(InvoiceService::class)->create(new Request([
        'reference' => 'REF-1', 'currency' => 'USD', 'issue_date' => '2026-12-06', 'due_date' => '2026-12-20',
        'products' => $lines,
    ]), null, $organization);
}

function createPurchaseOrder(?Organization $organization, array $lines): PurchaseOrder
{
    return app(PurchaseOrderService::class)->create(new Request([
        'reference' => 'REF-1', 'currency' => 'USD', 'issue_date' => '2026-12-06', 'delivery_type' => 'pickup',
        'products' => $lines,
    ]), null, $organization);
}

function expectNothingSaved(): void
{
    expect(Invoice::withTrashed()->count())->toBe(0)
        ->and(InvoiceLine::count())->toBe(0)
        ->and(PurchaseOrder::withTrashed()->count())->toBe(0)
        ->and(PurchaseOrderLine::count())->toBe(0)
        ->and(XeroInvoice::count())->toBe(0)
        ->and(XeroPurchaseOrder::count())->toBe(0)
        ->and(FieldValue::count())->toBe(0);
}

/*
 * Invoices
 */

test('an invoice Xero accepts is saved with its Xero record', function () {
    $invoice = createInvoice($this->linked, [xeroLine($this->widget)]);

    expect(Invoice::count())->toBe(1)
        ->and($invoice->invoiceLines()->count())->toBe(1)
        ->and(XeroInvoice::sole()->only(['xero_id', 'number', 'invoice_id', 'status']))->toBe([
            'xero_id' => 'xero-invoice-1', 'number' => 'INV-0001', 'invoice_id' => $invoice->id, 'status' => 'AUTHORISED',
        ]);

    [$call, $payload] = $this->xero->calls[0];

    expect($call)->toBe('invoices.store')
        ->and($payload['Contact']['ContactID'])->toBe('xero-contact-1')
        ->and($payload['LineItems'][0]['ItemCode'])->toBe('XERO-WID');
});

test('an invoice Xero rejects is not saved, and the reason is Xero\'s', function () {
    $this->xero->createFailure = RecordingXero::rejection("Item code 'ADM-179' is not valid", "Item code 'ADM-179' is not valid");

    try {
        createInvoice($this->linked, [xeroLine($this->adminFee)]);
        $this->fail('The invoice saved.');
    } catch (XeroPushFailed $e) {
        expect($e->fromXero)->toBeTrue()
            ->and($e->reason)->toBe("Xero rejected it: Item code 'ADM-179' is not valid.")
            ->and($e->getMessage())->toBe("The invoice wasn't saved. Xero rejected it: Item code 'ADM-179' is not valid.");
    }

    expectNothingSaved();
});

test('the invoice form rolls back a new contact and custom fields when Xero rejects it', function () {
    $this->xero->createFailure = RecordingXero::rejection('Account code 200 is not a valid code.');

    expect(fn () => Livewire::test(XeroPushInvoiceCreate::class)
        ->set('person_name', 'New Person')
        ->set('organization_id', $this->linked->id)
        ->set('organization_name', $this->linked->name)
        ->set('fields', [$this->projectCode->id => 'P-1'])
        ->call('saveWithProducts', ['products' => [xeroLine($this->widget)]])
    )->toThrow(XeroPushFailed::class, 'Account code 200 is not a valid code.');

    expectNothingSaved();
    expect(Person::count())->toBe(0);
});

test('an invoice for an organization with no Xero contact is refused before Xero is called', function () {
    expect(fn () => Livewire::test(XeroPushInvoiceCreate::class)
        ->set('organization_name', 'Brand New Co')
        ->set('fields', [$this->projectCode->id => 'P-1'])
        ->call('saveWithProducts', ['products' => [xeroLine($this->widget)]])
    )->toThrow(XeroPushFailed::class, "Brand New Co isn't linked to a Xero contact.");

    expectNothingSaved();
    expect(Organization::where('name', 'Brand New Co')->exists())->toBeFalse()
        ->and($this->xero->calls)->toBe([]);
});

test('an invoice with no organization is refused when Xero is connected', function () {
    expect(fn () => createInvoice(null, [xeroLine($this->widget)]))
        ->toThrow(XeroPushFailed::class, 'Choose an organization linked to a Xero contact.');

    expectNothingSaved();
    expect($this->xero->calls)->toBe([]);
});

dataset('failures that are not Xero rejections', [
    'network' => fn () => new ConnectException('cURL error 6: Could not resolve host: api.xero.com', new PsrRequest('POST', 'https://api.xero.com/api.xro/2.0/Invoices')),
    'expired token' => fn () => new Exception('Undefined array key "id_token"'),
    'a Xero outage' => fn () => new Exception('Server error: `POST https://api.xero.com/api.xro/2.0/Invoices` resulted in a `503 Service Unavailable` response'),
    'an error inside the package' => fn () => new Error('Call to a member function format() on null'),
]);

test('any other failure rolls the invoice back with a generic message, and is reported', function (Throwable $failure) {
    Exceptions::fake();
    $this->xero->createFailure = $failure;

    try {
        createInvoice($this->linked, [xeroLine($this->widget)]);
        $this->fail('The invoice saved.');
    } catch (XeroPushFailed $e) {
        expect($e->fromXero)->toBeFalse()
            ->and($e->getMessage())->toBe("The invoice wasn't saved. Something went wrong sending it to Xero. Check the Xero connection.")
            ->and($e->getPrevious())->toBe($failure);
    }

    expectNothingSaved();
    Exceptions::assertReported(get_class($failure));
})->with('failures that are not Xero rejections');

test('a Xero rejection is not reported as an error', function () {
    Exceptions::fake();
    $this->xero->createFailure = RecordingXero::rejection('Nope');

    expect(fn () => createInvoice($this->linked, [xeroLine($this->widget)]))->toThrow(XeroPushFailed::class);

    Exceptions::assertNothingReported();
});

test('an invoice is saved without Xero when Xero is not connected', function () {
    $this->xero = fakeXero(connected: false);

    createInvoice($this->unlinked, [xeroLine($this->adminFee)]);

    expect(Invoice::count())->toBe(1)
        ->and(XeroInvoice::count())->toBe(0)
        ->and(collect($this->xero->calls)->pluck(0)->all())->not->toContain('invoices.store');
});

test('an invoice is saved without Xero when the invoices setting is off', function () {
    Setting::create(['name' => 'xero_invoices', 'value' => 0]);

    createInvoice($this->unlinked, [xeroLine($this->adminFee)]);

    expect(Invoice::count())->toBe(1)
        ->and(XeroInvoice::count())->toBe(0)
        ->and($this->xero->calls)->toBe([]);
});

test('an invoices setting that was never saved counts as on', function () {
    expect(Setting::where('name', 'xero_invoices')->exists())->toBeFalse();

    createInvoice($this->linked, [xeroLine($this->widget)]);

    expect(XeroInvoice::count())->toBe(1);
});

test('an invoices setting that is on pushes', function () {
    Setting::create(['name' => 'xero_invoices', 'value' => 1]);

    createInvoice($this->linked, [xeroLine($this->widget)]);

    expect(XeroInvoice::count())->toBe(1);
});

test('an invoice from an order that Xero rejects leaves the order line uninvoiced', function () {
    $order = Order::create(['currency' => 'USD', 'organization_id' => $this->linked->id]);
    $orderProduct = $order->orderProducts()->create([
        'product_id' => $this->widget->id, 'quantity' => 4, 'price' => 10, 'amount' => 40, 'tax_rate' => 0, 'tax_amount' => 0, 'currency' => 'USD',
    ]);
    $before = $orderProduct->invoiceRemainder();

    $this->xero->createFailure = RecordingXero::rejection('Nope');

    expect(fn () => Livewire::test(XeroPushInvoiceCreate::class, ['fromModelType' => 'order', 'fromModelId' => $order->id])
        ->call('saveWithProducts', ['products' => [xeroLine($this->widget, ['order_product_id' => $orderProduct->id, 'quantity' => 4, 'amount' => '40.00'])]])
    )->toThrow(XeroPushFailed::class);

    expect(InvoiceLine::count())->toBe(0)
        ->and($orderProduct->fresh()->invoiceRemainder())->toBe($before)
        ->and($before['quantity'])->toEqual(4);
});

/*
 * Purchase orders
 */

test('a purchase order Xero accepts is saved with its Xero record', function () {
    $purchaseOrder = createPurchaseOrder($this->linked, [xeroLine($this->widget)]);

    expect(PurchaseOrder::count())->toBe(1)
        ->and(XeroPurchaseOrder::sole()->only(['xero_id', 'number', 'purchase_order_id']))->toBe([
            'xero_id' => 'xero-po-1', 'number' => 'PO-0001', 'purchase_order_id' => $purchaseOrder->id,
        ]);

    [$call, $url, $payload] = $this->xero->calls[0];

    expect([$call, $url])->toBe(['post', 'PurchaseOrders'])
        ->and($payload['Contact']['ContactID'])->toBe('xero-contact-1')
        ->and($payload['LineItems'][0]['ItemCode'])->toBe('XERO-WID');
});

test('a purchase order Xero rejects is not saved, and the reason is Xero\'s', function () {
    $this->xero->createFailure = RecordingXero::rejection("Item code 'ADM-179' is not valid");

    expect(fn () => Livewire::test(XeroPushPurchaseOrderCreate::class)
        ->set('person_name', 'New Person')
        ->set('organization_id', $this->linked->id)
        ->set('organization_name', $this->linked->name)
        ->set('delivery_type', 'pickup')
        ->set('fields', [$this->projectCode->id => 'P-1'])
        ->call('saveWithProducts', ['products' => [xeroLine($this->adminFee)]])
    )->toThrow(XeroPushFailed::class, "The purchase order wasn't saved. Xero rejected it: Item code 'ADM-179' is not valid.");

    expectNothingSaved();
    expect(Person::count())->toBe(0);
});

test('a purchase order for an organization with no Xero contact is refused before Xero is called', function () {
    expect(fn () => createPurchaseOrder($this->unlinked, [xeroLine($this->widget)]))
        ->toThrow(XeroPushFailed::class, "Unlinked Co isn't linked to a Xero contact.");

    expectNothingSaved();
    expect($this->xero->calls)->toBe([]);
});

test('any other failure rolls the purchase order back with a generic message, and is reported', function (Throwable $failure) {
    Exceptions::fake();
    $this->xero->createFailure = $failure;

    expect(fn () => createPurchaseOrder($this->linked, [xeroLine($this->widget)]))
        ->toThrow(XeroPushFailed::class, "The purchase order wasn't saved. Something went wrong sending it to Xero.");

    expectNothingSaved();
    Exceptions::assertReported(get_class($failure));
})->with('failures that are not Xero rejections');

test('a purchase order is saved without Xero when Xero is not connected', function () {
    $this->xero = fakeXero(connected: false);

    createPurchaseOrder($this->unlinked, [xeroLine($this->adminFee)]);

    expect(PurchaseOrder::count())->toBe(1)
        ->and(XeroPurchaseOrder::count())->toBe(0);
});

test('a purchase order is saved without Xero when the purchase orders setting is off', function () {
    Setting::create(['name' => 'xero_purchase_orders', 'value' => 0]);

    createPurchaseOrder($this->unlinked, [xeroLine($this->adminFee)]);

    expect(PurchaseOrder::count())->toBe(1)
        ->and(XeroPurchaseOrder::count())->toBe(0)
        ->and($this->xero->calls)->toBe([]);
});

test('the invoices setting does not switch off purchase orders', function () {
    Setting::create(['name' => 'xero_invoices', 'value' => 0]);

    createPurchaseOrder($this->linked, [xeroLine($this->widget)]);

    expect(XeroPurchaseOrder::count())->toBe(1);
});

test('the legacy purchase order form leaves no organization behind when Xero refuses it', function () {
    $this->post(route('laravel-crm.purchase-orders.store'), [
        'organization_name' => 'Legacy New Co',
        'issue_date' => now()->format(app('laravel-crm.settings')->get('date_format', 'Y/m/d')),
        'currency' => 'USD',
        'delivery_type' => 'pickup',
        'products' => [xeroLine($this->widget)],
    ]);

    expectNothingSaved();
    expect(Organization::where('name', 'Legacy New Co')->exists())->toBeFalse()
        ->and($this->xero->calls)->toBe([]);
});
