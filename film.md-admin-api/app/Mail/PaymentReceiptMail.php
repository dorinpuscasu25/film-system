<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Receipt of a card payment, emailed to the customer once the payment is captured. */
class PaymentReceiptMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, string|null>  $receipt  PaymentReceiptService::receipt()
     */
    public function __construct(public array $receipt, public ?string $pdf = null, public string $pdfName = 'bon-plata.pdf') {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('emails.payment_receipt.subject', ['amount' => $this->receipt['amount'], 'currency' => $this->receipt['currency']]),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.payments.receipt',
            with: ['r' => $this->receipt],
        );
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        if ($this->pdf === null) {
            return [];
        }

        return [Attachment::fromData(fn (): string => $this->pdf, $this->pdfName)->withMime('application/pdf')];
    }
}
