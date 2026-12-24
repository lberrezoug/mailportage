<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class AccountLink extends Mailable
{
    public function __construct(public readonly string $kind, public readonly string $link) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __("mail.{$this->kind}_subject", ['app' => config('app.name')]));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.account');
    }
}
