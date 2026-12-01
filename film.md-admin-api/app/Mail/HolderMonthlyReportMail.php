<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The monthly report is ready (art. 6.27: by the 8th of the next month). */
class HolderMonthlyReportMail extends Mailable
{
    use Queueable;

    /** @param  array<string, mixed>  $statement  HolderSettlementService::statement() */
    public function __construct(
        public string $holderName,
        public string $monthLabel,
        public array $statement,
        public string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Raportul filmelor tale — '.$this->monthLabel);
    }

    public function content(): Content
    {
        $money = fn (mixed $value): string => number_format((float) $value, 2, ',', '.').' MDL';
        $s = $this->statement;
        $payment = (float) $s['available'] > 0
            ? '<p><strong>Disponibil pentru plată: '.$money($s['available']).'</strong>. Plata se face până la data de 20, după primirea facturii / actului tău.</p>'
            : ((int) $s['unvalidated_sales'] > 0
                ? '<p>Plata este în așteptare: lipsesc date fiscale (statutul TVA). Te rugăm să ne contactezi ca să le completăm.</p>'
                : '<p>Suma cuvenită nu atinge încă pragul minim de plată ('.$money($s['min_payout']).') și rămâne în sold, reportată pentru perioadele următoare.</p>');

        return new Content(htmlString: '<p>Bună ziua, '.e($this->holderName).',</p>'
            .'<p>Raportul vânzărilor filmelor tale pentru '.e($this->monthLabel).' este disponibil în contul tău Filmoteca.md.</p>'
            .'<ul><li>Suma netă cuvenită pentru lună: '.$money($s['current_net']).'</li>'
            .'<li>Sold reportat din lunile precedente: '.$money($s['previous_balance']).'</li>'
            .((float) $s['pending_settlement'] > 0 ? '<li>În curs de decontare (sume încă nedecontate de App Store, rămân în evidență până la decontare): '.$money($s['pending_settlement']).'</li>' : '')
            .((float) ($s['paid_for_month'] ?? 0) > 0 ? '<li>Plătit deja pentru această lună: '.$money($s['paid_for_month']).'</li>' : '')
            .'<li>Sume reportate pentru perioadele următoare (după plățile efectuate): '.$money($s['carried_over']).'</li>'
            .((float) ($s['remaining_to_pay'] ?? 0) > 0 ? '<li>După plata sumei disponibile, soldul reportat va fi '.$money($s['carried_over_after_payment']).'</li>' : '')
            .'</ul>'
            .$payment
            .'<p><a href="'.e($this->url).'">Deschide raportul (PDF și Excel)</a></p>'
            .'<p>Echipa Filmoteca.md</p>');
    }
}
