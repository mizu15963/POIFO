<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * お問い合わせを運営に届けるメール（機能仕様 11.2）。メールソフトの返信でそのまま返せるよう Reply-To に入力者を入れる。
 * 送れなかったことを画面に出すため、キューに回さず同期で送る。
 */
class ContactMail extends Mailable
{
    /** @param array<string, mixed> $data name・email・category・details（項目名 => 値）・body・会員の情報 */
    public function __construct(public array $data) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '【ポイフォ】お問い合わせ（'.$this->data['category'].'）',
            replyTo: [new Address((string) $this->data['email'], (string) $this->data['name'])],
        );
    }

    public function content(): Content
    {
        return new Content(text: 'mail.contact');
    }
}
