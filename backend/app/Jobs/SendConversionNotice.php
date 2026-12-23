<?php

namespace App\Jobs;

use App\Mail\ConversionNoticeMail;
use App\Models\Conversion;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * 会員への成果のお知らせメール（機能仕様 6.4）。
 *
 * ポストバックの応答（10秒）を待たせないよう、台帳を記録したトランザクションのコミット後にキューで動かす。
 * 送るのは「このジョブが動いた時点の成果の状態」。判定中の直後に承認が届いて判定中のジョブが遅れても、
 * 確定の1通だけになる（古い状態を後から送らない）。
 *
 * 二度送らないよう、送る前に conversions.notified_status を条件付き UPDATE で先に押さえる（複数台・
 * キューのやり直しでも1通）。送信に失敗したら押さえた値を戻して例外を投げ、キューにやり直させる。
 * 送信中に成果の行をロックし続けると、同じ cv_id の通知の処理を待たせるので、ロックは使わない。
 */
class SendConversionNotice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** SES の一時的な失敗に備えて、間をあけてやり直す（秒） */
    public array $backoff = [60, 300];

    public function __construct(public int $conversionId) {}

    public function handle(): void
    {
        $conversion = Conversion::query()->with('user')->find($this->conversionId);

        if (! $conversion || ! self::shouldNotify($conversion)) {
            return;
        }

        $status = $conversion->status;
        $previous = $conversion->notified_status;

        // 同じ状態をまだ送っていないときだけ押さえる。ほかの台・やり直しが先に押さえていたら 0 行で何もしない
        $claimed = DB::table('conversions')
            ->where('id', $conversion->id)
            ->where('status', $status)
            ->where(fn ($q) => $previous === null ? $q->whereNull('notified_status') : $q->where('notified_status', $previous))
            ->update(['notified_status' => $status]);

        if ($claimed === 0) {
            return;
        }

        try {
            Mail::to($conversion->user->email)->send(new ConversionNoticeMail($conversion));
        } catch (\Throwable $e) {
            DB::table('conversions')
                ->where('id', $conversion->id)
                ->where('notified_status', $status)
                ->update(['notified_status' => $previous]);

            throw $e;
        }
    }

    /**
     * 送る条件（機能仕様 6.4）: 保留でない・0ポイントでない（判定中・確定を知らせた成果の否認は、否認の通知が0ポイントでも送る）・まだその状態を送っていない・
     * 会員が有効（退会・停止中は送らない）で、確認済みのアドレスがあり、受け取りの設定がオン。
     */
    public static function shouldNotify(Conversion $conversion): bool
    {
        $user = $conversion->user;

        return ! $conversion->isHeld()
            && ((int) $conversion->points > 0 || self::isRejectionOfNotifiedConversion($conversion))
            && $conversion->notified_status !== $conversion->status
            && $user instanceof User
            && $user->isActive()
            && $user->hasVerifiedEmail()
            && (bool) $user->email_conversion_notice;
    }

    /**
     * 判定中・確定をすでに知らせた成果の否認か。ASP によっては否認の通知の額が0で届くので、
     * ポイント数だけで決めると「判定中のメールは来たのに否認のメールが来ない」ことになる（2026-12-24 yamada さん）。
     */
    private static function isRejectionOfNotifiedConversion(Conversion $conversion): bool
    {
        return $conversion->status === Conversion::STATUS_REJECTED
            && in_array($conversion->notified_status, [Conversion::STATUS_PENDING, Conversion::STATUS_APPROVED], true);
    }
}
