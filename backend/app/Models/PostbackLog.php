<?php

namespace App\Models;

use App\Services\AdTrack\KickbackHandler;
use App\Services\Afb\PostbackHandler as AfbPostbackHandler;
use App\Services\GfRewards\PostbackHandler;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class PostbackLog extends Model
{
    public const UPDATED_AT = null;

    /** 管理画面から再処理したときの method（ASP から届いたものと区別する） */
    public const METHOD_REPROCESS = 'ADMIN';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['params' => 'array', 'hash_valid' => 'boolean', 'reprocessed_at' => 'datetime'];
    }

    /** 署名を付けない ASP（守りは秘密の受信パスと送信元 IP）。受信ログの詳細で「署名: なし」と出す */
    public const UNSIGNED_PROVIDERS = [KickbackHandler::PROVIDER, AfbPostbackHandler::PROVIDER];

    /** 通知に入っていた会員ID（users.uid）。GF Rewards は user_id、AD.TRACK は suid、afb は paid（uid＋案件ID）の uid 部分 */
    public function memberUid(): ?string
    {
        $params = $this->params ?? [];
        $uid = match ($this->provider) {
            AfbPostbackHandler::PROVIDER => is_scalar($params['paid'] ?? null) && (string) $params['paid'] !== ''
                ? AfbPostbackHandler::parsePaid((string) $params['paid'])['uid'] : null,
            default => $params['user_id'] ?? $params['suid'] ?? null,
        };

        return is_scalar($uid) && (string) $uid !== '' ? (string) $uid : null;
    }

    public function isUnsigned(): bool
    {
        return in_array($this->provider, self::UNSIGNED_PROVIDERS, true);
    }

    /** 「処理失敗」で、まだ管理画面から再処理していないか */
    public function canReprocess(): bool
    {
        return $this->result === 'error' && $this->reprocessed_at === null;
    }

    /**
     * まだ片付いていない「処理失敗」。ASP のリトライなどで、その通知の状態がすでに成果に反映されているものは除く
     * （未承認の通知は、成果が確定していれば反映済みとみなす）。件数は少ない前提なので PHP で絞る。
     *
     * @return Collection<int, self>
     */
    public static function unresolvedErrors(): Collection
    {
        $logs = self::query()->where('result', 'error')->whereNull('reprocessed_at')->orderBy('id')->get();
        $conversions = Conversion::query()
            ->whereIn('cv_id', $logs->pluck('cv_id')->filter()->unique())
            ->get()->keyBy(fn (Conversion $c) => $c->provider.':'.$c->cv_id);

        return $logs->reject(function (self $log) use ($conversions) {
            $conversion = $conversions[$log->provider.':'.$log->cv_id] ?? null;
            $status = match ($log->provider) {
                KickbackHandler::PROVIDER => KickbackHandler::statusOf($log->params ?? []),
                AfbPostbackHandler::PROVIDER => AfbPostbackHandler::statusOf($log->params ?? []),
                default => PostbackHandler::statusOf($log->params ?? []),
            };

            return $conversion && $status !== null
                && ($conversion->status === $status
                    || ($status === Conversion::STATUS_PENDING && $conversion->status !== Conversion::STATUS_PENDING));
        })->values();
    }
}
