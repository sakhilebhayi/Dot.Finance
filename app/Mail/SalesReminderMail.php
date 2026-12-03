<?php

namespace App\Mail;

use App\Models\Sales\SalesDocument;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/** A payment reminder for one invoice: before it is due, on the day, or after. Plain wording, no pressure tactics. */
class SalesReminderMail extends Mailable
{
    public function __construct(
        public SalesDocument $document,
        public string $stage,
        public int $offsetDays,
        public int $owedCents,
        public string $businessName,
        public ?string $viewUrl,
        public ?string $paymentInstructions,
        public ?string $replyToAddress = null,
        public ?string $unsubscribeUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        $subject = match ($this->stage) {
            'before_due' => 'Invoice '.$this->document->number.' falls due on '.$this->document->due_date->format('j M Y'),
            'on_due' => 'Invoice '.$this->document->number.' is due today',
            default => 'Invoice '.$this->document->number.' is '.$this->offsetDays.($this->offsetDays === 1 ? ' day' : ' days').' past due',
        };

        return new Envelope(subject: $subject.' ('.$this->businessName.')', replyTo: $this->replyToAddress ? [new Address($this->replyToAddress)] : []);
    }

    /** EA-5 (E-08): a one-click way to stop reminders, for mail clients that offer it (RFC 8058) and for the person reading. */
    public function headers(): Headers
    {
        return $this->unsubscribeUrl === null ? new Headers : new Headers(text: [
            'List-Unsubscribe' => '<'.$this->unsubscribeUrl.'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.sales.reminder');
    }
}
