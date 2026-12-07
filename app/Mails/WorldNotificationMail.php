<?php

namespace App\Mails;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class WorldNotificationMail extends Mailable
{
    public function __construct(public readonly string $heading, public readonly string $body) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '【Hivee】'.$this->heading);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.world-notification');
    }
}
