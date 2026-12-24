<?php

namespace App\Mail;

use App\Auth\Accounts;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A short text with one link. Names come from customers: they are cut to one line. */
final class Notice extends Mailable
{
    /**
     * @param  array<string, string|int>  $words
     * @param  list<string>  $lines
     */
    public function __construct(public readonly string $kind, public readonly array $words, public readonly string $path, public readonly array $lines = []) {}

    /** @param string|int $value */
    public static function oneLine(mixed $value): string
    {
        return trim((string) preg_replace('/[\p{C}\p{Zl}\p{Zp}]+/u', ' ', (string) $value));
    }

    private function say(string $part): string
    {
        $words = array_map(self::oneLine(...), $this->words) + ['app' => (string) config('app.name')];

        return isset($this->words['count']) ? trans_choice("alerts.{$this->kind}_$part", (int) $this->words['count'], $words) : __("alerts.{$this->kind}_$part", $words);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: config('app.name').(app()->getLocale() === 'fr' ? ' : ' : ': ').$this->say('subject'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.notice', with: ['body' => $this->say('body'), 'link' => Accounts::address($this->path),
            'details' => array_map(self::oneLine(...), $this->lines), 'settings' => Accounts::address('/alerts')]);
    }
}
