<?php

/*
 * An invoice that is in Xero is shown to the customer as Xero holds it:
 * preview, download, "get link" and Send use Xero's PDF and Xero's online
 * invoice link. When Xero is not connected or the call fails, each falls back
 * to the CRM's own PDF and portal link.
 */

use Barryvdh\DomPDF\ServiceProvider as DomPdfServiceProvider;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\GetLink;
use VentureDrake\LaravelCrm\Livewire\Invoices\InvoiceSend;
use VentureDrake\LaravelCrm\Mail\SendInvoice;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\XeroInvoice;
use VentureDrake\LaravelCrm\Support\PortalLink;

const XERO_DOC_PDF = "%PDF-1.4\n% Xero's invoice\n%%EOF";
const XERO_DOC_ONLINE_URL = 'https://in.xero.com/abc123';

/**
 * Stands in for the Xero facade: connected, with a token and tenant, and an
 * invoices() resource whose onlineUrl() can be told to throw.
 */
class XeroDocumentFake
{
    /** @var array<int, string> */
    public array $onlineUrlCalls = [];

    public ?Throwable $onlineUrlFailure = null;

    public function __construct(public bool $connected = true) {}

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function getAccessToken(): string
    {
        return 'xero-token';
    }

    public function getTenantId(): string
    {
        return 'xero-tenant';
    }

    public function invoices(): static
    {
        return $this;
    }

    public function onlineUrl(string $invoiceId): string
    {
        $this->onlineUrlCalls[] = $invoiceId;

        if ($this->onlineUrlFailure) {
            throw $this->onlineUrlFailure;
        }

        return XERO_DOC_ONLINE_URL;
    }
}

class XeroDocumentInvoiceSend extends InvoiceSend
{
    public function render()
    {
        return '<div></div>';
    }
}

function fakeXeroDocument(bool $connected = true): XeroDocumentFake
{
    $xero = new XeroDocumentFake($connected);

    app()->instance('xero', $xero);
    Facade::clearResolvedInstance('xero');

    return $xero;
}

function xeroDocumentInvoice(bool $inXero = true, array $attributes = []): Invoice
{
    $invoice = Invoice::create(array_merge([
        'invoice_id' => 'INV1001',
        'subtotal' => 100,
        'tax' => 10,
        'total' => 110,
        'currency' => 'USD',
        'issue_date' => now(),
        'due_date' => now()->addDays(30),
        'sent' => 0,
    ], $attributes));

    if ($inXero) {
        XeroInvoice::create([
            'invoice_id' => $invoice->id,
            'xero_type' => 'ACCREC',
            'xero_id' => 'xero-invoice-1',
            'number' => 'INV-0042',
            'status' => 'AUTHORISED',
        ]);
    }

    return $invoice->fresh();
}

function xeroDocumentPayload(Invoice $invoice, bool $xero = true): array
{
    return [
        'url' => PortalLink::for($invoice),
        'type' => 'invoice',
        'id' => $invoice->external_id,
        'title' => 'INV1001',
        'canMarkSent' => true,
        'xero' => $xero,
    ];
}

beforeEach(function () {
    $this->app->register(DomPdfServiceProvider::class);

    Setting::query()->delete();
    app('laravel-crm.settings')->forgetCache();

    // Http::fake() stubs stack and the first match wins, so a test changes
    // what Xero answers by replacing this response rather than faking again.
    $this->xeroResponse = Http::response(XERO_DOC_PDF, 200, ['Content-Type' => 'application/pdf']);
    Http::fake(fn () => $this->xeroResponse);
});

/*
 * Preview and download
 */

test('preview serves Xero\'s PDF for an invoice in Xero', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);
    fakeXeroDocument();

    $invoice = xeroDocumentInvoice();

    $response = $this->get(route('laravel-crm.invoices.preview', $invoice));

    $response->assertOk();
    expect($response->getContent())->toBe(XERO_DOC_PDF)
        ->and($response->headers->get('Content-Disposition'))->toStartWith('inline;')
        ->and($response->headers->get('Content-Disposition'))->toContain('invoice-inv-0042.pdf');

    Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://api.xero.com/api.xro/2.0/Invoices/xero-invoice-1'
        && $request->method() === 'GET'
        && $request->hasHeader('Accept', 'application/pdf')
        && $request->hasHeader('Xero-tenant-id', 'xero-tenant')
        && $request->hasHeader('Authorization', 'Bearer xero-token'));
});

test('download serves Xero\'s PDF for an invoice in Xero', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);
    fakeXeroDocument();

    $response = $this->get(route('laravel-crm.invoices.download', xeroDocumentInvoice()));

    $response->assertOk();
    expect($response->getContent())->toBe(XERO_DOC_PDF)
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment;');
});

test('preview falls back to the CRM PDF when Xero fails', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);
    Exceptions::fake();
    fakeXeroDocument();
    $this->xeroResponse = Http::response('Server error', 500);

    $response = $this->get(route('laravel-crm.invoices.preview', xeroDocumentInvoice()));

    $response->assertOk();
    expect(substr($response->getContent(), 0, 5))->toBe('%PDF-')
        ->and($response->getContent())->not->toBe(XERO_DOC_PDF);

    Exceptions::assertReported(fn (RequestException $e) => $e->response->status() === 500);
});

test('preview falls back to the CRM PDF when Xero answers with something other than a PDF', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);
    Exceptions::fake();
    fakeXeroDocument();
    $this->xeroResponse = Http::response(['Invoices' => []], 200);

    $response = $this->get(route('laravel-crm.invoices.preview', xeroDocumentInvoice()));

    $response->assertOk();
    expect(substr($response->getContent(), 0, 5))->toBe('%PDF-')
        ->and($response->getContent())->not->toContain('Invoices');

    Exceptions::assertReported(UnexpectedValueException::class);
});

test('preview serves the CRM PDF, without calling Xero, when Xero is not connected', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);

    // The TestCase stub: isConnected() is false.
    $response = $this->get(route('laravel-crm.invoices.preview', xeroDocumentInvoice()));

    $response->assertOk();
    expect(substr($response->getContent(), 0, 5))->toBe('%PDF-')
        ->and($response->getContent())->not->toBe(XERO_DOC_PDF);

    Http::assertNothingSent();
});

test('a CRM-only invoice never calls Xero', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);
    $xero = fakeXeroDocument();

    $invoice = xeroDocumentInvoice(false);

    $this->get(route('laravel-crm.invoices.preview', $invoice))->assertOk();
    $this->get(route('laravel-crm.invoices.download', $invoice))->assertOk();

    Http::assertNothingSent();
    expect($xero->onlineUrlCalls)->toBe([]);
});

/*
 * Get link
 */

test('the get-link button flags an invoice in Xero, and only that', function () {
    $this->actingAsUser(['crm_access' => 1]);

    $inXero = xeroDocumentInvoice();
    $crmOnly = xeroDocumentInvoice(false, ['invoice_id' => 'INV1002']);

    $payloadFor = function (Invoice $invoice) {
        $html = Blade::render('<x-crm-get-link-button :model="$invoice" />', ['invoice' => $invoice]);

        preg_match("/window\.Livewire\.dispatch\('crm-get-link', JSON\.parse\('(.*?)'\)\)/", $html, $matches);

        return json_decode(json_decode('"'.$matches[1].'"'), true)['payload'];
    };

    // The portal link is still minted: it is the fallback, and what the
    // button opens when the layout has no modal.
    expect($payloadFor($inXero)['xero'])->toBeTrue()
        ->and($payloadFor($inXero)['url'])->toContain('/p/invoices/')
        ->and($payloadFor($crmOnly)['xero'])->toBeFalse();
});

test('the get-link modal shows Xero\'s online invoice link for an invoice in Xero', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);
    $xero = fakeXeroDocument();

    $invoice = xeroDocumentInvoice();

    Livewire::test(GetLink::class)
        ->dispatch('crm-get-link', payload: xeroDocumentPayload($invoice))
        ->assertSet('show', true)
        ->assertSet('url', XERO_DOC_ONLINE_URL)
        ->assertSet('xeroLink', true)
        ->assertSee(__('laravel-crm::lang.xero_online_invoice_link_hint'))
        ->call('confirm')
        ->assertDispatched('crm-get-link-sent');

    // Mark as sent still marks the CRM invoice sent.
    expect((bool) $invoice->fresh()->sent)->toBeTrue();

    // The link is cached, so opening it again does not call Xero.
    Livewire::test(GetLink::class)
        ->dispatch('crm-get-link', payload: xeroDocumentPayload($invoice))
        ->assertSet('url', XERO_DOC_ONLINE_URL);

    expect($xero->onlineUrlCalls)->toBe(['xero-invoice-1']);
});

test('the get-link modal keeps the portal link when Xero has no online link', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);
    Exceptions::fake();
    $xero = fakeXeroDocument();
    $xero->onlineUrlFailure = new Exception('Invoice is not AUTHORISED');

    $invoice = xeroDocumentInvoice();
    $payload = xeroDocumentPayload($invoice);

    Livewire::test(GetLink::class)
        ->dispatch('crm-get-link', payload: $payload)
        ->assertSet('url', $payload['url'])
        ->assertSet('xeroLink', false)
        ->assertSee(__('laravel-crm::lang.link_expires_days', ['days' => PortalLink::DAYS]));

    Exceptions::assertReported(fn (Exception $e) => $e->getMessage() === 'Invoice is not AUTHORISED');

    // A failure is not cached: the next open asks Xero again.
    $xero->onlineUrlFailure = null;

    Livewire::test(GetLink::class)
        ->dispatch('crm-get-link', payload: $payload)
        ->assertSet('url', XERO_DOC_ONLINE_URL);
});

test('the get-link modal does not fetch a Xero link for a user who cannot view the invoice', function () {
    $this->actingAsUserWithPermissions([]);
    $xero = fakeXeroDocument();

    Livewire::test(GetLink::class)
        ->dispatch('crm-get-link', payload: xeroDocumentPayload(xeroDocumentInvoice()))
        ->assertForbidden();

    expect($xero->onlineUrlCalls)->toBe([]);
});

test('the get-link modal ignores the Xero flag when Xero is not connected', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);

    $invoice = xeroDocumentInvoice();
    $payload = xeroDocumentPayload($invoice);

    Livewire::test(GetLink::class)
        ->dispatch('crm-get-link', payload: $payload)
        ->assertSet('url', $payload['url'])
        ->assertSet('xeroLink', false);
});

/*
 * Send
 */

function xeroDocumentPerson(): Person
{
    $person = Person::create(['first_name' => 'Jane', 'last_name' => 'Smith']);
    $person->emails()->create(['address' => 'jane@example.com', 'primary' => 1]);

    return $person;
}

test('sending an invoice in Xero attaches Xero\'s PDF and links to Xero\'s online invoice', function () {
    Mail::fake();
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);
    fakeXeroDocument();

    $invoice = xeroDocumentInvoice(true, ['person_id' => xeroDocumentPerson()->id]);

    Livewire::test(XeroDocumentInvoiceSend::class, ['invoice' => $invoice])
        ->call('open')
        ->call('send')
        ->assertHasNoErrors();

    Mail::assertSent(SendInvoice::class, function (SendInvoice $mail) {
        return $mail->onlineInvoiceLink === XERO_DOC_ONLINE_URL
            && str_ends_with($mail->pdf, '/invoice-inv-0042.pdf')
            && file_get_contents(storage_path($mail->pdf)) === XERO_DOC_PDF;
    });

    expect((bool) $invoice->fresh()->sent)->toBeTrue();
});

test('sending an invoice in Xero falls back to the CRM PDF and portal link when Xero fails', function () {
    Mail::fake();
    Exceptions::fake();
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);
    $xero = fakeXeroDocument();
    $xero->onlineUrlFailure = new Exception('Xero is down');
    $this->xeroResponse = Http::response('Server error', 503);

    $invoice = xeroDocumentInvoice(true, ['person_id' => xeroDocumentPerson()->id]);

    Livewire::test(XeroDocumentInvoiceSend::class, ['invoice' => $invoice])
        ->call('open')
        ->call('send')
        ->assertHasNoErrors();

    Mail::assertSent(SendInvoice::class, function (SendInvoice $mail) use ($invoice) {
        $pdf = file_get_contents(storage_path($mail->pdf));

        return str_contains($mail->onlineInvoiceLink, '/p/invoices/'.$invoice->external_id)
            && str_starts_with($pdf, '%PDF-')
            && $pdf !== XERO_DOC_PDF;
    });
});

test('sending a CRM-only invoice never calls Xero', function () {
    Mail::fake();
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);
    $xero = fakeXeroDocument();

    $invoice = xeroDocumentInvoice(false, ['person_id' => xeroDocumentPerson()->id]);

    Livewire::test(XeroDocumentInvoiceSend::class, ['invoice' => $invoice])
        ->call('open')
        ->call('send')
        ->assertHasNoErrors();

    Http::assertNothingSent();
    expect($xero->onlineUrlCalls)->toBe([]);

    // The CRM's own number, as before.
    Mail::assertSent(SendInvoice::class, fn (SendInvoice $mail) => str_ends_with($mail->pdf, '/invoice-'.strtolower($invoice->invoice_id).'.pdf'));
});
