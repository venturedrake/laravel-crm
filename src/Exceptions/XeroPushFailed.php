<?php

namespace VentureDrake\LaravelCrm\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A new invoice or purchase order could not be sent to Xero.
 *
 * Thrown inside the document's save transaction, so the save rolls back with
 * it. getMessage() is for a save that was refused ("The invoice wasn't saved.
 * Xero rejected it: ..."). $reason is the same cause without that framing,
 * for a save that went ahead anyway (`laravel-crm.xero.require_push=false`).
 *
 * No Dcblogdev reference lives here, so it is safe to load on an install
 * without the Xero package.
 */
class XeroPushFailed extends RuntimeException
{
    /**
     * @param  string  $reason  why, in words for the user: Xero's own when $fromXero
     * @param  string  $document  the document in words, e.g. "invoice"
     * @param  bool  $fromXero  whether $reason is Xero's own validation message
     */
    public function __construct(
        public readonly string $reason,
        public readonly string $document,
        public readonly bool $fromXero = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct(ucfirst(__('laravel-crm::lang.xero_push_not_saved', [
            'document' => $document,
            'reason' => $reason,
        ])), 0, $previous);
    }

    /**
     * The warning for a document that was saved without reaching Xero.
     */
    public function savedWarning(): string
    {
        return ucfirst(__('laravel-crm::lang.xero_push_saved_warning', [
            'document' => $this->document,
            'reason' => $this->reason,
        ]));
    }
}
