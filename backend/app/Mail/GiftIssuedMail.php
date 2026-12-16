<?php

namespace App\Mail;

use App\Models\WithdrawalRequest;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * デジタルギフトを発行したお知らせ（機能仕様 7.7）。ギフトのURLは現金と同じなので、本人の確認済みアドレスにだけ送る。
 */
class GiftIssuedMail extends Mailable
{
    public string $methodName;

    public bool $isBank;

    public int $amountYen;

    public string $giftUrl;

    public ?string $expiresAt;

    public function __construct(WithdrawalRequest $request)
    {
        $this->methodName = $request->exchangeMethodName();
        $this->isBank = $request->exchange_method === 'dg_bank';
        $this->amountYen = $request->transferYen();
        $this->giftUrl = (string) $request->gift_url;
        $this->expiresAt = $request->gift_expires_at?->timezone(config('app.timezone'))->format('Y年n月j日 H:i');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: '【ポイフォ】ポイント交換のギフトをお届けします');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.gift-issued');
    }
}
