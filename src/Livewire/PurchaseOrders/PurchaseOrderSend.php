<?php

namespace VentureDrake\LaravelCrm\Livewire\PurchaseOrders;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Component;
use Mary\Traits\Toast;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeExceptionInterface;
use VentureDrake\LaravelCrm\Http\Rules\EmailAddressList;
use VentureDrake\LaravelCrm\Livewire\Traits\SuggestsRecipients;
use VentureDrake\LaravelCrm\Mail\SendPurchaseOrder;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\PurchaseOrder;
use VentureDrake\LaravelCrm\Support\PdfContactDetails;
use VentureDrake\LaravelCrm\Support\PdfLogo;
use VentureDrake\LaravelCrm\Support\PdfTemplateRegistry;
use VentureDrake\LaravelCrm\Support\PortalLink;

class PurchaseOrderSend extends Component
{
    use AuthorizesRequests, SuggestsRecipients, Toast;

    public bool $showSendPurchaseOrder = false;

    public $purchaseOrder;

    public $to;

    public $subject;

    public $message;

    public $cc;

    public $pdf;

    public $signedUrl;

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

    public function mount(PurchaseOrder $purchaseOrder)
    {
        $this->purchaseOrder = $purchaseOrder;
        $this->to = ($purchaseOrder->person) ? ($purchaseOrder->person->getPrimaryEmail()->address ?? null) : null;
        $this->subject = view('laravel-crm::mail.templates.send-purchase-order.subject', ['purchaseOrder' => $this->purchaseOrder])->render();
        $this->message = view('laravel-crm::mail.templates.send-purchase-order.message', ['purchaseOrder' => $this->purchaseOrder])->render();
    }

    public function send()
    {
        $this->authorize('update', $this->purchaseOrder);

        $this->validate();

        $this->generateUrl();

        if ($this->purchaseOrder->person) {
            $email = $this->purchaseOrder->person->getPrimaryEmail();
            $phone = $this->purchaseOrder->person->getPrimaryPhone();
            $address = $this->purchaseOrder->person->getPrimaryAddress();
        }

        if ($this->purchaseOrder->organization) {
            $organization_address = $this->purchaseOrder->organization->getPrimaryAddress();
        }

        $pdfLocation = 'laravel-crm/'.strtolower(class_basename($this->purchaseOrder)).'/'.$this->purchaseOrder->id.'/';

        File::ensureDirectoryExists(storage_path('app/'.$pdfLocation));

        $this->pdf = 'app/'.$pdfLocation.'purchase-order-'.strtolower($this->purchaseOrder->purchase_order_id).'.pdf';

        Pdf::setOption([
            'fontDir' => public_path('vendor/laravel-crm/fonts'),
        ])
            ->loadView(PdfTemplateRegistry::viewForModel('purchase-order', $this->purchaseOrder), [
                'purchaseOrder' => $this->purchaseOrder,
                'dateFormat' => app('laravel-crm.settings')->get('date_format', config('laravel-crm.date_format')),
                'taxName' => app('laravel-crm.settings')->get('tax_name', 'Tax'),
                'contactDetails' => PdfContactDetails::for('purchase-order'),
                'email' => $email ?? null,
                'phone' => $phone ?? null,
                'address' => $address ?? null,
                'organization_address' => $organization_address ?? null,
                'fromName' => app('laravel-crm.settings')->get('organization_name', null),
                'logo' => PdfLogo::fromSettings(),
            ])->save(storage_path($this->pdf));

        // A refused connection or a rejected address surfaces here. Keep the
        // drawer open with what was typed rather than letting it become a 500.
        try {
            Mail::send(new SendPurchaseOrder([
                'to' => EmailAddressList::parse($this->to),
                'subject' => $this->subject,
                'message' => $this->message,
                'cc' => $this->cc,
                'onlinePurchaseOrderLink' => $this->signedUrl,
                'pdf' => $this->pdf,
            ]));
        } catch (TransportExceptionInterface|MimeExceptionInterface $e) {
            Log::error('[laravel-crm] purchase order send failed', [
                'exception' => $e,
                'purchase_order_id' => $this->purchaseOrder->id,
            ]);

            $this->error(ucfirst(__('laravel-crm::lang.email_could_not_be_sent', [
                'reason' => Str::limit($e->getMessage(), 150),
            ])));

            return;
        }

        // The Sent badge reads this flag, and nothing else sets it on a send.
        $this->purchaseOrder->update(['sent' => 1]);

        $this->dispatch('crm-document-sent');

        $this->success(
            ucfirst(trans('laravel-crm::lang.purchase_order_sent'))
        );

        $this->resetFields();

        $this->showSendPurchaseOrder = false;
    }

    public function generateUrl()
    {
        $this->signedUrl = PortalLink::for($this->purchaseOrder);
    }

    protected function recipientPerson(): ?Person
    {
        return $this->purchaseOrder?->person;
    }

    private function resetFields()
    {
        $this->reset('to', 'subject', 'message', 'cc');
    }

    public function render()
    {
        return view('laravel-crm::livewire.purchase-orders.purchase-order-send');
    }
}
