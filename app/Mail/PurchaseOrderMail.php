<?php

namespace App\Mail;

use App\Models\Purchases\PurchaseOrder;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A purchase order for a supplier, with its PDF. */
class PurchaseOrderMail extends Mailable
{
    public function __construct(
        public PurchaseOrder $order,
        public string $businessName,
        public ?string $body,
        public string $pdf,
        public string $filename,
        public ?string $replyToAddress = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Purchase order '.$this->order->number.' from '.$this->businessName, replyTo: $this->replyToAddress ? [new Address($this->replyToAddress)] : []);
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.purchases.order');
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->pdf, $this->filename)->withMime('application/pdf')];
    }
}
