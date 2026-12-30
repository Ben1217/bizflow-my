<?php

namespace App\Mail;

use App\Models\InvoiceNotification;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Says that an invoice is not valid and needs the user. It has the number, the status and a link, and no details of the
 * customer or the company, because emails are not private.
 */
class InvoiceNeedsYou extends Mailable
{
    public function __construct(private readonly InvoiceNotification $notification) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Invoice {$this->number()}: {$this->notification->result->label()}");
    }

    public function content(): Content
    {
        return new Content(text: 'mail.invoice-needs-you', with: [
            'number' => $this->number(),
            'status' => $this->notification->result->label(),
            'advice' => $this->notification->result->advice(),
            // From the settings and not from the request, which could name another server.
            'link' => rtrim((string) config('app.url'), '/')."/companies/{$this->notification->company_id}/invoices/{$this->notification->sales_document_id}",
        ]);
    }

    private function number(): string
    {
        return (string) $this->notification->invoice?->number;
    }
}
