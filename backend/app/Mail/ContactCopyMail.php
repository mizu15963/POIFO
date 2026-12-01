<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** お問い合わせを送った人への控え（内容の写しつき。機能仕様 11.2） */
class ContactCopyMail extends Mailable implements ShouldQueue
{
    use Queueable;

    /** @param array<string, string|null> $data */
    public function __construct(public array $data) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '【ポイフォ】お問い合わせを受け付けました');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.contact-copy');
    }
}
