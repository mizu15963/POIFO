<?php

namespace App\Mail;

use App\Models\Conversion;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * 会員への成果のお知らせ（機能仕様 6.4）。
 * 二度送らないための記録と合わせて送るので、このメール自体はキューに入れず SendConversionNotice の中で送る。
 * 会員IDや金融情報など、成果の内容以外の個人情報は載せない。
 */
class ConversionNoticeMail extends Mailable
{
    private const SUBJECTS = [
        Conversion::STATUS_PENDING => '【ポイフォ】ポイントが判定中になりました',
        Conversion::STATUS_APPROVED => '【ポイフォ】ポイントが確定しました',
        Conversion::STATUS_REJECTED => '【ポイフォ】ポイントが否認されました',
    ];

    public const STATUS_LABELS = [
        Conversion::STATUS_PENDING => '判定中',
        Conversion::STATUS_APPROVED => '確定',
        Conversion::STATUS_REJECTED => '否認',
    ];

    public string $status;

    public string $statusLabel;

    public string $campaignName;

    public ?string $actionName;

    public int $points;

    public ?string $occurredAt;

    public function __construct(Conversion $conversion)
    {
        $this->status = $conversion->status;
        $this->statusLabel = self::STATUS_LABELS[$conversion->status];
        $this->campaignName = $conversion->campaign_name ?: '（案件名なし）';
        $this->actionName = $conversion->cv_action_name ?: null;
        $this->points = (int) $conversion->points;
        $this->occurredAt = ($conversion->cv_at ?? $conversion->created_at)?->timezone(config('app.timezone'))->format('Y年n月j日 H:i');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: self::SUBJECTS[$this->status]);
    }

    public function content(): Content
    {
        return new Content(text: 'mail.conversion-notice');
    }
}
