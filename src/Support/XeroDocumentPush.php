<?php

namespace VentureDrake\LaravelCrm\Support;

use Carbon\Carbon;
use Dcblogdev\Xero\Facades\Xero;
use Illuminate\Support\Facades\Log;
use Throwable;
use UnexpectedValueException;
use VentureDrake\LaravelCrm\Exceptions\XeroPushFailed;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\PurchaseOrder;
use VentureDrake\LaravelCrm\Models\Setting;

/**
 * Sends a new invoice or purchase order to Xero.
 *
 * The services call this as the last step of the save transaction, so a
 * document is only saved when Xero accepts it. Anything that goes wrong comes
 * out as XeroPushFailed, which rolls the save back:
 *
 *  - Xero's own validation error (a 400 whose body is Xero's JSON) becomes
 *    "Xero rejected the invoice: <Xero's messages>".
 *  - Anything else - a 5xx, an expired token, a network failure, even an
 *    \Error from inside the Xero package - is report()ed and becomes a short
 *    generic message. Its raw text is no use to the person saving.
 *  - A document whose organization has no Xero contact is refused before
 *    Xero is called at all.
 *
 * Once Xero has accepted the document, a rollback of the CRM save voids it
 * in Xero again (undoOnRollback()).
 *
 * The Xero package has no exception classes of its own: a 4xx is a plain
 * \Exception carrying the response body, so that body is the only way to tell
 * a rejection from an outage.
 *
 * Every Dcblogdev call in the package's document flow lives here, behind
 * appliesTo(), which checks XeroIntegration::connected().
 */
class XeroDocumentPush
{
    /**
     * Whether a new document should be pushed: Xero is installed and
     * connected, and the document's sync setting is not switched off. A
     * setting that was never saved counts as on.
     *
     * @param  string  $settingName  `xero_invoices` or `xero_purchase_orders`
     */
    public static function appliesTo(string $settingName): bool
    {
        if (! XeroIntegration::connected()) {
            return false;
        }

        $value = Setting::where('name', $settingName)->value('value');

        return $value === null || filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Create the invoice in Xero, authorised.
     *
     * @return array<string, mixed> Xero's invoice, with at least InvoiceID
     *
     * @throws XeroPushFailed
     */
    public static function pushInvoice(Invoice $invoice): array
    {
        $document = __('laravel-crm::lang.invoice');
        $contactId = static::contactId($invoice, $document);

        $lineItems = [];

        foreach ($invoice->invoiceLines()->orderBy('order')->get() as $line) {
            $lineItems[] = static::lineItem($line, 'OUTPUT', $line->product->sales_account ?? 200);
        }

        try {
            $xeroInvoice = Xero::invoices()->store([
                'Type' => 'ACCREC',
                'Status' => 'AUTHORISED',
                'Contact' => [
                    'ContactID' => $contactId,
                ],
                'LineItems' => $lineItems,
                'Date' => ($invoice->issue_date) ? $invoice->issue_date->format('Y-m-d') : Carbon::now()->format('Y-m-d'),
                'DueDate' => ($invoice->due_date) ? $invoice->due_date->format('Y-m-d') : Carbon::now()->addDays(30)->format('Y-m-d'),
                'Reference' => $invoice->reference,
            ]);
        } catch (Throwable $e) {
            static::fail($e, $document);
        }

        if (! is_array($xeroInvoice) || empty($xeroInvoice['InvoiceID'])) {
            static::fail(new UnexpectedValueException('Xero accepted invoice '.$invoice->invoice_id.' but returned no InvoiceID.'), $document);
        }

        // It is authorised, so voided - not deleted, which Xero only allows
        // for a draft.
        $xeroId = $xeroInvoice['InvoiceID'];
        static::undoOnRollback('invoice', $xeroId, (string) $invoice->invoice_id, 'VOIDED',
            fn () => Xero::invoices()->update($xeroId, ['Status' => 'VOIDED']));

        return $xeroInvoice;
    }

    /**
     * Create the purchase order in Xero, authorised.
     *
     * @return array<string, mixed> Xero's purchase order, with at least PurchaseOrderID
     *
     * @throws XeroPushFailed
     */
    public static function pushPurchaseOrder(PurchaseOrder $purchaseOrder): array
    {
        $document = __('laravel-crm::lang.purchase_order');
        $contactId = static::contactId($purchaseOrder, $document);

        $lineItems = [];

        foreach ($purchaseOrder->purchaseOrderLines()->orderBy('order')->get() as $line) {
            $lineItems[] = static::lineItem($line, 'INPUT', $line->product->purchase_account ?? 300);
        }

        try {
            $response = Xero::post('PurchaseOrders', [
                'Status' => 'AUTHORISED',
                'Contact' => [
                    'ContactID' => $contactId,
                ],
                'LineItems' => $lineItems,
                'Date' => ($purchaseOrder->issue_date) ? $purchaseOrder->issue_date->format('Y-m-d') : Carbon::now()->format('Y-m-d'),
                'DeliveryDate' => ($purchaseOrder->delivery_date) ? $purchaseOrder->delivery_date->format('Y-m-d') : Carbon::now()->addDays(30)->format('Y-m-d'),
                'Reference' => $purchaseOrder->reference,
                'DeliveryInstructions' => $purchaseOrder->delivery_instructions,
            ]);
        } catch (Throwable $e) {
            static::fail($e, $document);
        }

        $xeroPurchaseOrder = is_array($response) ? ($response['body']['PurchaseOrders'][0] ?? null) : null;

        if (! is_array($xeroPurchaseOrder) || empty($xeroPurchaseOrder['PurchaseOrderID'])) {
            static::fail(new UnexpectedValueException('Xero accepted purchase order '.$purchaseOrder->purchase_order_id.' but returned no PurchaseOrderID.'), $document);
        }

        $xeroId = $xeroPurchaseOrder['PurchaseOrderID'];
        static::undoOnRollback('purchase order', $xeroId, (string) $purchaseOrder->purchase_order_id, 'DELETED',
            fn () => Xero::post('PurchaseOrders/'.$xeroId, ['Status' => 'DELETED']));

        return $xeroPurchaseOrder;
    }

    /**
     * Once Xero has the document, the CRM save can still roll back - a
     * custom field, the Xero mirror row, or the commit itself failing. Then
     * the document is taken back out of Xero, so neither side has it.
     *
     * Undoing it can fail too. That is logged with both numbers and
     * reported, for someone to void it in Xero by hand; it never replaces
     * the error that caused the rollback.
     */
    protected static function undoOnRollback(string $document, string $xeroId, string $number, string $status, callable $undo): void
    {
        TransactionRollback::onRollback(function () use ($document, $xeroId, $number, $status, $undo) {
            try {
                $undo();
            } catch (Throwable $e) {
                Log::error("Xero {$document} {$xeroId} was created for {$document} {$number}, which was then not saved in the CRM, and it could not be set to {$status} in Xero. Set it to {$status} in Xero by hand.", [
                    'xero_id' => $xeroId,
                    'crm_number' => $number,
                    'exception' => $e,
                ]);

                report($e);
            }
        });
    }

    /**
     * The Xero contact the document goes to: always its organization's.
     *
     * @param  Invoice|PurchaseOrder  $document
     *
     * @throws XeroPushFailed
     */
    protected static function contactId($document, string $label): string
    {
        $organization = $document->organization;

        if (! $organization) {
            throw new XeroPushFailed(ucfirst(__('laravel-crm::lang.xero_organization_missing', ['document' => $label])), $label);
        }

        $contactId = $organization->xeroContact?->contact_id;

        if (! $contactId) {
            throw new XeroPushFailed(ucfirst(__('laravel-crm::lang.xero_contact_missing', ['name' => $organization->name])), $label);
        }

        return $contactId;
    }

    /**
     * One line as Xero takes it. ItemCode is left out when the line's
     * product has no Xero item: Xero rejects a code it does not know, and
     * takes a line with no code as a plain description line.
     */
    protected static function lineItem($line, string $taxType, $accountCode): array
    {
        $item = [
            'Description' => XeroLineItem::description($line),
            'Quantity' => $line->quantity,
            'UnitAmount' => $line->price / 100,
            'TaxType' => $taxType,
            'AccountCode' => $accountCode,
        ];

        $itemCode = XeroLineItem::itemCode($line);

        if ($itemCode !== null && $itemCode !== '') {
            $item['ItemCode'] = $itemCode;
        }

        return $item;
    }

    /**
     * Turn whatever the Xero call threw into XeroPushFailed.
     *
     * @throws XeroPushFailed
     */
    protected static function fail(Throwable $e, string $document): never
    {
        $messages = static::validationMessages($e->getMessage());

        if ($messages) {
            throw new XeroPushFailed(
                ucfirst(__('laravel-crm::lang.xero_push_rejected', ['document' => $document, 'reason' => implode(' ', $messages)])),
                $document,
                true,
                $e
            );
        }

        report($e);

        throw new XeroPushFailed(ucfirst(__('laravel-crm::lang.xero_push_failed', ['document' => $document])), $document, false, $e);
    }

    /**
     * Xero's validation messages, when the error is the body of a Xero
     * ValidationException; an empty array for anything else.
     *
     * @return array<int, string>
     */
    public static function validationMessages(string $body): array
    {
        $error = json_decode($body, true);

        if (! is_array($error) || ($error['Type'] ?? null) !== 'ValidationException') {
            return [];
        }

        $messages = [];

        foreach ($error['Elements'] ?? [] as $element) {
            foreach ($element['ValidationErrors'] ?? [] as $validationError) {
                $message = trim((string) ($validationError['Message'] ?? ''));

                if ($message !== '') {
                    $messages[] = static::sentence($message);
                }
            }
        }

        if (! $messages && ! empty($error['Message'])) {
            $messages[] = static::sentence(trim((string) $error['Message']));
        }

        return array_values(array_unique($messages));
    }

    protected static function sentence(string $message): string
    {
        return preg_match('/[.!?]$/', $message) ? $message : $message.'.';
    }
}
