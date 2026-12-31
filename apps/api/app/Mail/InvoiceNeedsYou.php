<?php

namespace App\Mail;

use App\Enums\DocumentType;
use App\Models\InvoiceNotification;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Says that an invoice, credit note or debit note is not valid and needs the user. It has the number, the status and a link, and no details of the
 * customer or the company, because emails are not private.
 */
class InvoiceNeedsYou extends Mailable
{
    public function __construct(private readonly InvoiceNotification $notification) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->name()}: {$this->notification->result->label()}");
    }

    public function content(): Content
    {
        return new Content(text: 'mail.invoice-needs-you', with: [
            'name' => $this->name(),
            'status' => $this->notification->result->label(),
            'advice' => $this->notification->result->advice($this->type()),
            // From the settings and not from the request, which could name another server.
            'link' => rtrim((string) config('app.url'), '/')."/companies/{$this->notification->company_id}/{$this->type()->folder()}/{$this->notification->sales_document_id}",
        ]);
    }

    private function name(): string
    {
        return ucfirst($this->type()->noun())." {$this->notification->document?->number}";
    }

    private function type(): DocumentType
    {
        return $this->notification->document->type ?? DocumentType::Invoice;
    }
}
