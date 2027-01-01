<?php

namespace VentureDrake\LaravelCrm\Livewire\Invoices;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Mary\Traits\Toast;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeExceptionInterface;
use VentureDrake\LaravelCrm\Http\Rules\EmailAddressList;
use VentureDrake\LaravelCrm\Livewire\Traits\SuggestsRecipients;
use VentureDrake\LaravelCrm\Mail\SendInvoice;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Support\PdfContactDetails;
use VentureDrake\LaravelCrm\Support\PdfLogo;
use VentureDrake\LaravelCrm\Support\PdfTemplateRegistry;
use VentureDrake\LaravelCrm\Support\PortalLink;
use VentureDrake\LaravelCrm\Support\XeroInvoiceDocument;

class InvoiceSend extends Component
{
    use AuthorizesRequests, SuggestsRecipients, Toast;

    public bool $showSendInvoice = false;

    public $invoice;

    public $to;

    public $subject;

    public $message;

    public $cc;

    public $pdf;

    public $signedUrl;

    public $type = 'button';

    #[Locked]
    public bool $shared = false;

    /**
     * Returns validation rules.
     *
     * @return array
     */
    protected function rules()
    {
        return [
            'to' => ['required', new EmailAddressList],
            'subject' => 'required|string',
            'message' => 'required|string',
        ];
    }

    /**
     * With no invoice this is the one instance an index page shares across its rows,
     * opened for a row by the invoice-send event. Pre-filling waits for open(), because
     * rendering the templates here costs every row whether it is sent or not.
     */
    public function mount($invoice = null)
    {
        $this->invoice = $invoice;
        $this->shared = $invoice === null;
    }

    #[On('invoice-send')]
    public function open(?int $id = null): void
    {
        if (! $this->shared && $id !== null && $id !== $this->invoice->id) {
            return;
        }

        if (! $invoice = $this->shared ? Invoice::find($id) : $this->invoice) {
            return;
        }

        $this->authorize('view', $invoice);

        $this->resetValidation();
        $this->reset('cc');

        $this->invoice = $invoice;
        $this->to = ($invoice->person) ? ($invoice->person->getPrimaryEmail()->address ?? null) : null;
        $this->subject = view('laravel-crm::mail.templates.send-invoice.subject', ['invoice' => $invoice])->render();
        $this->message = view('laravel-crm::mail.templates.send-invoice.message', ['invoice' => $invoice])->render();

        $this->showSendInvoice = true;
    }

    public function send()
    {
        abort_unless($this->invoice, 404);

        $this->authorize('update', $this->invoice);

        $this->validate();

        $this->generateUrl();

        if ($this->invoice->person) {
            $email = $this->invoice->person->getPrimaryEmail();
            $phone = $this->invoice->person->getPrimaryPhone();
            $address = $this->invoice->person->getPrimaryAddress();
        }

        if ($this->invoice->organization) {
            $organization_address = $this->invoice->organization->getPrimaryAddress();
        }

        $pdfLocation = 'laravel-crm/'.strtolower(class_basename($this->invoice)).'/'.$this->invoice->id.'/';

        File::ensureDirectoryExists(storage_path('app/'.$pdfLocation));

        // Named like InvoiceController::pdfFilename(): Xero's number when the
        // invoice is in Xero. A Xero number can carry any prefix, "/" included,
        // so it is cut down to characters that are safe in a path.
        $number = preg_replace('/[^a-z0-9._-]+/', '-', strtolower($this->invoice->xeroInvoice->number ?? $this->invoice->invoice_id));
        $this->pdf = 'app/'.$pdfLocation.'invoice-'.$number.'.pdf';

        // An invoice in Xero goes out as Xero's own PDF; the CRM's is the
        // fallback when Xero is not connected or does not hand it over.
        if ($xeroPdf = XeroInvoiceDocument::pdf($this->invoice)) {
            File::put(storage_path($this->pdf), $xeroPdf);
        } else {
            Pdf::setOption([
                'fontDir' => public_path('vendor/laravel-crm/fonts'),
            ])
                ->loadView(PdfTemplateRegistry::viewForModel('invoice', $this->invoice), [
                    'invoice' => $this->invoice,
                    'dateFormat' => app('laravel-crm.settings')->get('date_format', config('laravel-crm.date_format')),
                    'taxName' => app('laravel-crm.settings')->get('tax_name', 'Tax'),
                    'contactDetails' => PdfContactDetails::for('invoice'),
                    'paymentInstructions' => app('laravel-crm.settings')->get('invoice_payment_instructions', null),
                    'email' => $email ?? null,
                    'phone' => $phone ?? null,
                    'address' => $address ?? null,
                    'organization_address' => $organization_address ?? null,
                    'fromName' => app('laravel-crm.settings')->get('organization_name', null),
                    'logo' => PdfLogo::fromSettings(),
                ])->save(storage_path($this->pdf));
        }

        // A refused connection or a rejected address surfaces here. Keep the
        // drawer open with what was typed rather than letting it become a 500.
        try {
            Mail::send(new SendInvoice([
                'to' => EmailAddressList::parse($this->to),
                'subject' => $this->subject,
                'message' => $this->message,
                'cc' => $this->cc,
                'onlineInvoiceLink' => $this->signedUrl,
                'pdf' => $this->pdf,
            ]));
        } catch (TransportExceptionInterface|MimeExceptionInterface $e) {
            Log::error('[laravel-crm] invoice send failed', [
                'exception' => $e,
                'invoice_id' => $this->invoice->id,
            ]);

            $this->error(ucfirst(__('laravel-crm::lang.email_could_not_be_sent', [
                'reason' => Str::limit($e->getMessage(), 150),
            ])));

            return;
        }

        // The Sent badge reads this flag, and nothing else sets it on a send.
        $this->invoice->update(['sent' => 1]);

        $this->dispatch('crm-document-sent');

        $this->success(
            ucfirst(trans('laravel-crm::lang.invoice_sent'))
        );

        $this->resetFields();

        $this->showSendInvoice = false;
    }

    public function generateUrl()
    {
        // Xero's online invoice link for an invoice in Xero, else the portal's.
        $this->signedUrl = XeroInvoiceDocument::onlineUrl($this->invoice) ?? PortalLink::for($this->invoice);
    }

    protected function recipientPerson(): ?Person
    {
        return $this->invoice?->person;
    }

    private function resetFields()
    {
        $this->reset('to', 'subject', 'message', 'cc');
    }

    public function render()
    {
        return view('laravel-crm::livewire.invoices.invoice-send');
    }
}
