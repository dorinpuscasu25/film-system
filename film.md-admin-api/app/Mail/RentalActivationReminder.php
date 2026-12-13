<?php

namespace App\Mail;

use App\Models\ContentEntitlement;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class RentalActivationReminder extends Mailable
{
    use Queueable;

    public function __construct(public ContentEntitlement $rental) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: match ($this->rental->user->preferred_locale) {
            'en' => 'Your film is waiting — start watching soon',
            'ru' => 'Ваш фильм ждёт — начните просмотр',
            default => 'Filmul tău te așteaptă — începe vizionarea în curând',
        });
    }

    public function content(): Content
    {
        $locale = $this->rental->user->preferred_locale ?: 'ro';
        $title = $this->rental->content->getTranslation('title', $locale, false) ?: $this->rental->content->original_title;
        $deadline = $this->rental->activation_deadline_at->copy()->timezone('Europe/Chisinau')->format('d.m.Y H:i');
        $text = match ($locale) {
            'en' => ['You have not started your film yet:', 'Start watching before', 'Your purchased viewing period starts with the first playback.', 'Open film'],
            'ru' => ['Вы ещё не начали просмотр фильма:', 'Начните просмотр до', 'Купленный период просмотра начнётся при первом воспроизведении.', 'Открыть фильм'],
            default => ['Încă nu ai început filmul:', 'Începe vizionarea până la', 'Perioada procurată de vizionare începe abia la prima redare.', 'Deschide filmul'],
        };
        $url = rtrim(config('app.frontend_url', 'https://filmoteca.md'), '/').'/movie/'.rawurlencode($this->rental->content->slug);

        return new Content(htmlString: '<p>'.e($text[0]).' <strong>'.e($title).'</strong></p><p>'.e($text[1]).' '.e($deadline).' (Europe/Chișinău).</p><p>'.e($text[2]).'</p><p><a href="'.e($url).'">'.e($text[3]).'</a></p>');
    }
}
