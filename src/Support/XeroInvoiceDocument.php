<?php

namespace VentureDrake\LaravelCrm\Support;

use Dcblogdev\Xero\Facades\Xero;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;
use UnexpectedValueException;
use VentureDrake\LaravelCrm\Models\Invoice;

/**
 * Xero's own copy of an invoice the CRM has pushed to or synced from Xero:
 * the PDF Xero renders and the online invoice link Xero hosts.
 *
 * For such an invoice the customer should see the document Xero holds, not
 * the CRM's. Preview, download, "get link" and Send ask here first and fall
 * back to the CRM PDF and portal link when this returns null - Xero not
 * connected, the call failing, or Xero refusing (an online link only exists
 * for an AUTHORISED or PAID sales invoice). Failures are report()ed.
 *
 * Every Dcblogdev call for this lives here, behind applies(), which checks
 * XeroIntegration::connected().
 */
class XeroInvoiceDocument
{
    public const API_URL = 'https://api.xero.com/api.xro/2.0/Invoices/';

    /**
     * Whether the invoice has a Xero copy and Xero is connected to fetch it.
     */
    public static function applies(Invoice $invoice): bool
    {
        return (bool) $invoice->xeroInvoice?->xero_id && XeroIntegration::connected();
    }

    /**
     * The PDF Xero renders for the invoice, or null.
     *
     * Xero::get() sends `Accept: application/json` and json_decodes the body,
     * so the request is made here with Xero's token instead. Not cached: the
     * document changes as payments come in.
     */
    public static function pdf(Invoice $invoice): ?string
    {
        if (! static::applies($invoice)) {
            return null;
        }

        try {
            $response = Http::withToken(Xero::getAccessToken())
                ->withHeaders([
                    'Xero-tenant-id' => Xero::getTenantId(),
                    'Accept' => 'application/pdf',
                ])
                ->timeout(30)
                ->get(static::API_URL.rawurlencode($invoice->xeroInvoice->xero_id))
                ->throw();

            $body = $response->body();

            if (! str_starts_with($body, '%PDF')) {
                throw new UnexpectedValueException('Xero returned something other than a PDF for invoice '.$invoice->xeroInvoice->xero_id.'.');
            }

            return $body;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Xero's online invoice link, or null.
     *
     * The link is stable per invoice, so it is cached to keep repeat opens
     * off Xero's rate limit. A failure is not cached, so the next open tries
     * again.
     */
    public static function onlineUrl(Invoice $invoice): ?string
    {
        if (! static::applies($invoice)) {
            return null;
        }

        $xeroId = $invoice->xeroInvoice->xero_id;

        try {
            $url = Cache::remember(
                'laravel-crm.xero.online-invoice.'.$xeroId,
                now()->addDays(7),
                fn () => Xero::invoices()->onlineUrl($xeroId)
            );
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        if (! is_string($url) || $url === '') {
            Cache::forget('laravel-crm.xero.online-invoice.'.$xeroId);

            return null;
        }

        return $url;
    }
}
