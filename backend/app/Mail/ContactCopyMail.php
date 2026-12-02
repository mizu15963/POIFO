<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * お問い合わせを送った人への受付の知らせ（機能仕様 11.2）。
 * ログインなしで任意のアドレスを入れて送れるため、入力された内容は載せない定型文にする（迷惑メールの中継に使われないように）。
 * 載せるのは受付日時と種類（選択肢の名前で、自由に書ける文字は入らない）だけ
 */
class ContactCopyMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $category, public string $receivedAt) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '【ポイフォ】お問い合わせを受け付けました');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.contact-copy');
    }
}
