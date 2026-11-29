<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class LoginCodeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $code,
        public int $expiresInMinutes,
        public ?string $ipAddress = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('emails.login_code.subject'),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.auth.login-code',
            with: [
                'userName' => $this->user->name,
                'code' => $this->code,
                'expiresInMinutes' => $this->expiresInMinutes,
                'ipAddress' => $this->ipAddress ?? '—',
                'requestedAt' => now()->timezone('Europe/Chisinau')->format('d.m.Y H:i'),
            ],
        );
    }
}
