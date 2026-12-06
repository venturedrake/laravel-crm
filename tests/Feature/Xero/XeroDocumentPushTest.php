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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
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
use VentureDrake\LaravelCrm\Support\TransactionRollback;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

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

/**
 * Forms whose custom-field save fails after the service has pushed the
 * document to Xero.
 */
class XeroPushFailingFieldsInvoiceCreate extends XeroPushInvoiceCreate
{
    protected function saveCustomFields($model): void
    {
        throw new RuntimeException('custom fields failed');
    }
}

class XeroPushFailingFieldsPurchaseOrderCreate extends XeroPushPurchaseOrderCreate
{
    protected function saveCustomFields($model): void
    {
        throw new RuntimeException('custom fields failed');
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

afterEach(function () {
    TransactionRollback::forceFallback(false);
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

test('the invoice form rolls back a new contact and custom fields when Xero rejects it, and keeps what was entered', function () {
    $this->xero->createFailure = RecordingXero::rejection('Account code 200 is not a valid code.');
    $lines = [xeroLine($this->widget, ['quantity' => 3, 'amount' => '30.00', 'comments' => 'Kept'])];

    Livewire::test(XeroPushInvoiceCreate::class)
        ->set('person_name', 'New Person')
        ->set('organization_id', $this->linked->id)
        ->set('organization_name', $this->linked->name)
        ->set('fields', [$this->projectCode->id => 'P-1'])
        ->call('saveWithProducts', ['products' => $lines])
        ->assertHasErrors('xero')
        ->assertNoRedirect()
        ->assertSet('products', $lines)
        ->assertSet('person_name', 'New Person')
        ->assertSet('fields', [$this->projectCode->id => 'P-1'])
        ->tap(fn ($component) => expect($component->errors()->first('xero'))
            ->toBe("The invoice wasn't saved. Xero rejected it: Account code 200 is not a valid code."));

    expectNothingSaved();
    expect(Person::count())->toBe(0);
});

test('the invoice form clears Xero\'s reason once a retry is saved', function () {
    $this->xero->createFailure = RecordingXero::rejection('Nope');

    $component = Livewire::test(XeroPushInvoiceCreate::class)
        ->set('organization_id', $this->linked->id)
        ->set('organization_name', $this->linked->name)
        ->call('saveWithProducts', ['products' => [xeroLine($this->widget)]])
        ->assertHasErrors('xero');

    $this->xero->createFailure = null;

    $component->call('saveWithProducts', ['products' => [xeroLine($this->widget)]])
        ->assertHasNoErrors()
        ->assertRedirect(route('laravel-crm.invoices.index'));

    expect(Invoice::count())->toBe(1)
        ->and(XeroInvoice::count())->toBe(1);
});

test('an invoice for an organization with no Xero contact is refused before Xero is called', function () {
    Livewire::test(XeroPushInvoiceCreate::class)
        ->set('organization_name', 'Brand New Co')
        ->set('fields', [$this->projectCode->id => 'P-1'])
        ->call('saveWithProducts', ['products' => [xeroLine($this->widget)]])
        ->assertHasErrors('xero')
        ->tap(fn ($component) => expect($component->errors()->first('xero'))
            ->toBe("The invoice wasn't saved. Brand New Co isn't linked to a Xero contact. Run the Xero contact sync or link it first."));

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

    Livewire::test(XeroPushInvoiceCreate::class, ['fromModelType' => 'order', 'fromModelId' => $order->id])
        ->call('saveWithProducts', ['products' => [xeroLine($this->widget, ['order_product_id' => $orderProduct->id, 'quantity' => 4, 'amount' => '40.00'])]])
        ->assertHasErrors('xero');

    expect(InvoiceLine::count())->toBe(0)
        ->and($orderProduct->fresh()->invoiceRemainder())->toBe($before)
        ->and($before['quantity'])->toEqual(4);
});

test('a line whose product has no Xero item is sent without an item code', function () {
    createInvoice($this->linked, [xeroLine($this->adminFee), xeroLine($this->widget)]);

    $lineItems = $this->xero->calls[0][1]['LineItems'];

    expect($lineItems[0])->not->toHaveKey('ItemCode')
        ->and($lineItems[0]['Description'])->toBe('Admin fee')
        ->and($lineItems[1]['ItemCode'])->toBe('XERO-WID');
});

test('a purchase order line whose product has no Xero item is sent without an item code', function () {
    createPurchaseOrder($this->linked, [xeroLine($this->adminFee)]);

    expect($this->xero->calls[0][2]['LineItems'][0])->not->toHaveKey('ItemCode');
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

    Livewire::test(XeroPushPurchaseOrderCreate::class)
        ->set('person_name', 'New Person')
        ->set('organization_id', $this->linked->id)
        ->set('organization_name', $this->linked->name)
        ->set('delivery_type', 'pickup')
        ->set('fields', [$this->projectCode->id => 'P-1'])
        ->call('saveWithProducts', ['products' => [xeroLine($this->adminFee)]])
        ->assertHasErrors('xero')
        ->tap(fn ($component) => expect($component->errors()->first('xero'))
            ->toBe("The purchase order wasn't saved. Xero rejected it: Item code 'ADM-179' is not valid."))
        ->assertNoRedirect()
        ->assertSet('products', [xeroLine($this->adminFee)]);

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
    Setting::updateOrCreate(['name' => 'date_format'], ['value' => 'Y-m-d']);

    $this->from(route('laravel-crm.purchase-orders.create'))
        ->post(route('laravel-crm.purchase-orders.store'), [
            'organization_name' => 'Legacy New Co',
            'issue_date' => '2026-12-06',
            'currency' => 'USD',
            'delivery_type' => 'pickup',
            'products' => [xeroLine($this->widget)],
        ])
        ->assertRedirect(route('laravel-crm.purchase-orders.create'))
        ->assertSessionHasErrors(['xero' => "The purchase order wasn't saved. Legacy New Co isn't linked to a Xero contact. Run the Xero contact sync or link it first."])
        ->assertSessionHasInput('organization_name', 'Legacy New Co');

    expectNothingSaved();
    expect(Organization::where('name', 'Legacy New Co')->exists())->toBeFalse()
        ->and($this->xero->calls)->toBe([]);
});

test('the legacy purchase order form saves a purchase order Xero accepts', function () {
    Setting::updateOrCreate(['name' => 'date_format'], ['value' => 'Y-m-d']);

    $this->post(route('laravel-crm.purchase-orders.store'), [
        'organization_name' => $this->linked->name,
        'organization_id' => $this->linked->id,
        'issue_date' => '2026-12-06',
        'currency' => 'USD',
        'delivery_type' => 'pickup',
        'products' => [xeroLine($this->widget)],
    ])->assertSessionHasNoErrors()->assertRedirect(route('laravel-crm.purchase-orders.index'));

    expect(PurchaseOrder::count())->toBe(1)
        ->and(XeroPurchaseOrder::count())->toBe(1);
});

/*
 * The API
 */

function xeroApiHeaders(): array
{
    $user = User::create([
        'name' => 'Xero API User', 'email' => 'xero-api-'.uniqid().'@example.com', 'password' => bcrypt('secret'), 'crm_access' => true,
    ]);

    return ['Authorization' => 'Bearer '.$user->createToken('xero-api')->plainTextToken, 'Accept' => 'application/json'];
}

function postXeroApiInvoice($test, Organization $organization, Product $product)
{
    return $test->withHeaders(xeroApiHeaders())->postJson('/crm/api/v2/invoices', [
        'reference' => 'API-1',
        'currency' => 'USD',
        'issue_date' => '2026-12-06T00:00:00Z',
        'due_date' => '2026-12-20T00:00:00Z',
        'organization_id' => $organization->external_id,
        'line_items' => [[
            'product_id' => $product->external_id, 'quantity' => 1, 'unit_price' => 10.00, 'amount' => 10.00,
        ]],
    ]);
}

test('the API answers a Xero rejection with a 422 on xero, and saves nothing', function () {
    $this->xero->createFailure = RecordingXero::rejection("Item code 'ADM-179' is not valid");

    postXeroApiInvoice($this, $this->linked, $this->adminFee->refresh())
        ->assertStatus(422)
        ->assertJsonPath('errors.xero.0', "The invoice wasn't saved. Xero rejected it: Item code 'ADM-179' is not valid.");

    expectNothingSaved();
});

test('the API creates an invoice Xero accepts', function () {
    postXeroApiInvoice($this, $this->linked, $this->widget->refresh())->assertCreated();

    expect(XeroInvoice::count())->toBe(1);
});

/*
 * The real form view
 */

test('the invoice form shows Xero\'s reason next to Save', function () {
    $this->xero->createFailure = RecordingXero::rejection("Item code 'ADM-179' is not valid");

    Livewire::test(InvoiceCreate::class)
        ->assertDontSeeHtml('data-xero-push-error')
        ->set('organization_id', $this->linked->id)
        ->set('organization_name', $this->linked->name)
        ->call('saveWithProducts', ['products' => [xeroLine($this->adminFee)]])
        ->assertSeeHtml('data-xero-push-error')
        ->assertSee("The invoice wasn't saved. Xero rejected it: Item code 'ADM-179' is not valid.");
});

test('the purchase order form shows Xero\'s reason next to Save', function () {
    $this->xero->createFailure = RecordingXero::rejection("Item code 'ADM-179' is not valid");

    Livewire::test(PurchaseOrderCreate::class)
        ->set('organization_id', $this->linked->id)
        ->set('organization_name', $this->linked->name)
        ->set('delivery_type', 'pickup')
        ->call('saveWithProducts', ['products' => [xeroLine($this->adminFee)]])
        ->assertSeeHtml('data-xero-push-error')
        ->assertSee("The purchase order wasn't saved. Xero rejected it: Item code 'ADM-179' is not valid.");
});

/*
 * laravel-crm.xero.require_push = false: a failed push saves anyway, warns,
 * and leaves the document out of Xero.
 */

test('with require_push off, an invoice Xero rejects is saved with a warning', function () {
    config(['laravel-crm.xero.require_push' => false]);
    Exceptions::fake();
    $this->xero->createFailure = RecordingXero::rejection("Item code 'ADM-179' is not valid");

    Livewire::test(XeroPushInvoiceCreate::class)
        ->set('organization_id', $this->linked->id)
        ->set('organization_name', $this->linked->name)
        ->call('saveWithProducts', ['products' => [xeroLine($this->adminFee)]])
        ->assertHasNoErrors()
        ->assertRedirect(route('laravel-crm.invoices.index'));

    expect(Invoice::count())->toBe(1)
        ->and(InvoiceLine::count())->toBe(1)
        ->and(XeroInvoice::count())->toBe(0)
        ->and(session('mary.toast.title'))->toBe('Invoice created')
        ->and(session('mary.toast.description'))->toBe("The invoice was saved, but not sent to Xero. Xero rejected it: Item code 'ADM-179' is not valid.");

    // Not blocking any more, so not lost either.
    Exceptions::assertReported(XeroPushFailed::class);
});

test('with require_push off, an invoice for an organization with no Xero contact is saved with a warning', function () {
    config(['laravel-crm.xero.require_push' => false]);

    $invoice = createInvoice($this->unlinked, [xeroLine($this->widget)]);

    expect($invoice->exists)->toBeTrue()
        ->and(XeroInvoice::count())->toBe(0)
        ->and($this->xero->calls)->toBe([]);
});

test('with require_push off, the service holds the warning only for the invoice it was about', function () {
    config(['laravel-crm.xero.require_push' => false]);
    $service = app(InvoiceService::class);

    $service->create(new Request(['currency' => 'USD', 'products' => [xeroLine($this->widget)]]), null, $this->unlinked);

    expect($service->xeroPushWarning())->toBe("The invoice was saved, but not sent to Xero. Unlinked Co isn't linked to a Xero contact. Run the Xero contact sync or link it first.");

    $service->create(new Request(['currency' => 'USD', 'products' => [xeroLine($this->widget)]]), null, $this->linked);

    expect($service->xeroPushWarning())->toBeNull()
        ->and(XeroInvoice::count())->toBe(1);
});

test('with require_push off, the API saves a rejected invoice and returns the warning', function () {
    config(['laravel-crm.xero.require_push' => false]);
    $this->xero->createFailure = RecordingXero::rejection("Item code 'ADM-179' is not valid");

    postXeroApiInvoice($this, $this->linked, $this->adminFee->refresh())
        ->assertCreated()
        ->assertJsonPath('warnings.0', "The invoice was saved, but not sent to Xero. Xero rejected it: Item code 'ADM-179' is not valid.");

    expect(Invoice::count())->toBe(1)
        ->and(XeroInvoice::count())->toBe(0);
});

test('the API returns no warnings for an invoice Xero accepted', function () {
    postXeroApiInvoice($this, $this->linked, $this->widget->refresh())
        ->assertCreated()
        ->assertJsonMissingPath('warnings');
});

test('with require_push off, a purchase order Xero rejects is saved with a warning', function () {
    config(['laravel-crm.xero.require_push' => false]);
    Exceptions::fake();
    $this->xero->createFailure = new Exception('Server error: 503 Service Unavailable');

    Livewire::test(XeroPushPurchaseOrderCreate::class)
        ->set('organization_id', $this->linked->id)
        ->set('organization_name', $this->linked->name)
        ->set('delivery_type', 'pickup')
        ->call('saveWithProducts', ['products' => [xeroLine($this->widget)]])
        ->assertHasNoErrors()
        ->assertRedirect(route('laravel-crm.purchase-orders.index'));

    expect(PurchaseOrder::count())->toBe(1)
        ->and(XeroPurchaseOrder::count())->toBe(0)
        ->and(session('mary.toast.description'))->toBe('The purchase order was saved, but not sent to Xero. Something went wrong sending it to Xero. Check the Xero connection.');

    Exceptions::assertReported(Exception::class);
});

test('with require_push off, the legacy purchase order form saves and warns', function () {
    config(['laravel-crm.xero.require_push' => false]);
    Setting::updateOrCreate(['name' => 'date_format'], ['value' => 'Y-m-d']);

    $this->post(route('laravel-crm.purchase-orders.store'), [
        'organization_name' => 'Legacy New Co',
        'issue_date' => '2026-12-06',
        'currency' => 'USD',
        'delivery_type' => 'pickup',
        'products' => [xeroLine($this->widget)],
    ])->assertSessionHasNoErrors()->assertRedirect(route('laravel-crm.purchase-orders.index'));

    expect(PurchaseOrder::count())->toBe(1)
        ->and(XeroPurchaseOrder::count())->toBe(0);
});

/*
 * A rollback after Xero accepted the document takes it back out of Xero.
 */

function xeroCallsNamed(RecordingXero $xero, string $name): array
{
    return array_values(array_filter($xero->calls, fn ($call) => $call[0] === $name));
}

test('an invoice Xero accepted is voided there when the form\'s custom fields fail', function () {
    expect(fn () => Livewire::test(XeroPushFailingFieldsInvoiceCreate::class)
        ->set('organization_id', $this->linked->id)
        ->set('organization_name', $this->linked->name)
        ->call('saveWithProducts', ['products' => [xeroLine($this->widget)]])
    )->toThrow(RuntimeException::class, 'custom fields failed');

    expectNothingSaved();
    expect(xeroCallsNamed($this->xero, 'invoices.update'))->toBe([
        ['invoices.update', 'xero-invoice-1', ['Status' => 'VOIDED']],
    ]);
});

test('a purchase order Xero accepted is deleted there when the form\'s custom fields fail', function () {
    expect(fn () => Livewire::test(XeroPushFailingFieldsPurchaseOrderCreate::class)
        ->set('organization_id', $this->linked->id)
        ->set('organization_name', $this->linked->name)
        ->set('delivery_type', 'pickup')
        ->call('saveWithProducts', ['products' => [xeroLine($this->widget)]])
    )->toThrow(RuntimeException::class, 'custom fields failed');

    expectNothingSaved();
    expect(xeroCallsNamed($this->xero, 'post'))->toBe([
        ['post', 'PurchaseOrders', $this->xero->calls[0][2]],
        ['post', 'PurchaseOrders/xero-po-1', ['Status' => 'DELETED']],
    ]);
});

test('an invoice is voided in Xero when its Xero record cannot be saved', function () {
    Event::listen('eloquent.creating: '.XeroInvoice::class, function () {
        throw new RuntimeException('mirror row failed');
    });

    expect(fn () => createInvoice($this->linked, [xeroLine($this->widget)]))
        ->toThrow(RuntimeException::class, 'mirror row failed');

    expectNothingSaved();
    expect(xeroCallsNamed($this->xero, 'invoices.update'))->toHaveCount(1);
});

test('a purchase order is deleted in Xero when its Xero record cannot be saved', function () {
    Event::listen('eloquent.creating: '.XeroPurchaseOrder::class, function () {
        throw new RuntimeException('mirror row failed');
    });

    expect(fn () => createPurchaseOrder($this->linked, [xeroLine($this->widget)]))
        ->toThrow(RuntimeException::class, 'mirror row failed');

    expect(PurchaseOrder::withTrashed()->count())->toBe(0)
        ->and(end($this->xero->calls))->toBe(['post', 'PurchaseOrders/xero-po-1', ['Status' => 'DELETED']]);
});

test('a void that fails is logged and reported, and the original error still surfaces', function () {
    Exceptions::fake();
    Log::spy();

    $this->xero->voidFailure = new Exception('Server error: 503 Service Unavailable');

    expect(fn () => DB::transaction(function () {
        createInvoice($this->linked, [xeroLine($this->widget)]);

        throw new RuntimeException('the outer save failed');
    }))->toThrow(RuntimeException::class, 'the outer save failed');

    expectNothingSaved();
    Exceptions::assertReported(fn (Exception $e) => $e === $this->xero->voidFailure);
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'xero-invoice-1')
        && str_contains($message, 'VOIDED')
        && $context['xero_id'] === 'xero-invoice-1'
        && $context['crm_number'] !== '');
});

test('a committed invoice is never voided, even when a later transaction rolls back', function () {
    createInvoice($this->linked, [xeroLine($this->widget)]);

    expect(fn () => DB::transaction(fn () => throw new RuntimeException('unrelated')))->toThrow(RuntimeException::class);

    expect(Invoice::count())->toBe(1)
        ->and(xeroCallsNamed($this->xero, 'invoices.update'))->toBe([]);
});

/*
 * The same on Laravel 11 and early 12, which have no DB::afterRollBack():
 * TransactionRollback falls back to the transaction events.
 */

test('without afterRollBack, an invoice committed into an outer transaction is voided when that rolls back', function () {
    TransactionRollback::forceFallback();

    expect(fn () => DB::transaction(function () {
        createInvoice($this->linked, [xeroLine($this->widget)]);

        throw new RuntimeException('the outer save failed');
    }))->toThrow(RuntimeException::class, 'the outer save failed');

    expectNothingSaved();
    expect(xeroCallsNamed($this->xero, 'invoices.update'))->toBe([
        ['invoices.update', 'xero-invoice-1', ['Status' => 'VOIDED']],
    ]);
});

test('without afterRollBack, a rollback inside the service voids the invoice', function () {
    TransactionRollback::forceFallback();

    Event::listen('eloquent.creating: '.XeroInvoice::class, function () {
        throw new RuntimeException('mirror row failed');
    });

    expect(fn () => createInvoice($this->linked, [xeroLine($this->widget)]))->toThrow(RuntimeException::class);

    expect(xeroCallsNamed($this->xero, 'invoices.update'))->toHaveCount(1);
});

test('without afterRollBack, a committed invoice is never voided', function () {
    TransactionRollback::forceFallback();

    DB::transaction(fn () => createInvoice($this->linked, [xeroLine($this->widget)]));
    createInvoice($this->linked, [xeroLine($this->widget)]);

    expect(fn () => DB::transaction(fn () => throw new RuntimeException('unrelated')))->toThrow(RuntimeException::class);

    expect(Invoice::count())->toBe(2)
        ->and(xeroCallsNamed($this->xero, 'invoices.update'))->toBe([]);
});

test('without afterRollBack, a rollback of an inner savepoint leaves the outer document alone', function () {
    TransactionRollback::forceFallback();

    DB::transaction(function () {
        createInvoice($this->linked, [xeroLine($this->widget)]);

        try {
            DB::transaction(fn () => throw new RuntimeException('inner'));
        } catch (RuntimeException) {
            //
        }
    });

    expect(Invoice::count())->toBe(1)
        ->and(xeroCallsNamed($this->xero, 'invoices.update'))->toBe([]);
});
