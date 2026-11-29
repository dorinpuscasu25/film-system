<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** payments:health — payments the team must look at. */
class PaymentsAlertMail extends Mailable
{
    use Queueable;

    /** @param  array<int, array{title: string, detail: string}>  $issues */
    public function __construct(
        public array $issues,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '['.config('app.name').'] Plăți: '.count($this->issues).' probleme',
        );
    }

    public function content(): Content
    {
        $items = collect($this->issues)
            ->map(fn (array $issue): string => '<li><strong>'.e($issue['title']).'</strong>: '.e($issue['detail']).'</li>')
            ->implode('');

        return new Content(
            htmlString: '<p>Plăți care cer atenție:</p><ul>'.$items.'</ul><p>Verificați în admin → Finanțe → Plăți și refunduri.</p>',
        );
    }
}
