<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Before the 20th (art. 6.29): what is to be paid to titulari for last month, and what is missing. */
class ReportingPayoutsDueMail extends Mailable
{
    use Queueable;

    /** @param  array<int, array<string, mixed>>  $statements */
    public function __construct(public string $monthLabel, public array $statements, public int $unvalidated, public bool $closed) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '['.config('app.name').'] Plăți către titulari — '.$this->monthLabel);
    }

    public function content(): Content
    {
        $money = fn (mixed $value): string => number_format((float) $value, 2, ',', '.').' MDL';
        $rows = collect($this->statements)->map(fn (array $s): string => '<li><strong>'.e($s['holder']['name']).'</strong>: '.$money($s['available'])
            .(empty($s['fiscal_document_received']) ? ' — factură/act neprimit' : '')
            .(! empty($s['payouts']) ? ' — plată înregistrată' : '').'</li>')->implode('');

        return new Content(htmlString: '<p>Plăți de făcut până la data de 20 pentru '.e($this->monthLabel).':</p>'
            .($rows !== '' ? '<ul>'.$rows.'</ul>' : '<p>Niciun titular nu are sumă disponibilă peste prag.</p>')
            .(! $this->closed ? '<p>Atenție: luna nu este încă închisă în Raportare → Decontări.</p>' : '')
            .($this->unvalidated > 0 ? '<p>'.$this->unvalidated.' vânzări sunt nevalidate (date fiscale lipsă) și blochează plata titularilor respectivi.</p>' : '')
            .'<p>Marchează plățile în admin → Raportare → Decontări.</p>');
    }
}
