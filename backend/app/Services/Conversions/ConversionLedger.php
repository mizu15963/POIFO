<?php

namespace App\Services\Conversions;

use App\Jobs\SendConversionNotice;
use App\Models\Conversion;
use App\Models\PointTransaction;
use App\Models\User;
use App\Services\AdTrack\KickbackHandler;
use App\Services\Afb\PostbackHandler as AfbPostbackHandler;
use App\Services\GfRewards\PostbackHandler;
use App\Services\Members\MemberNoticeService;
use App\Services\Referrals\ReferralService;
use Illuminate\Support\Facades\DB;

/**
 * 成果（conversions）とポイント台帳への反映。ASP 共通（GF Rewards・AD.TRACK・afb）。
 *
 * - cv_id で重複・状態遷移を管理する（未承認 → 承認／否認。確定後の変更は受け付けない）
 *   確定後に違う状態（承認 ⇔ 否認）の通知が来たら、台帳は変えずに conversions.conflict_status に記録して管理者が確かめる
 * - 未承認は「判定中」、承認で「確定」、否認で「否認」としてポイント台帳に反映する
 * - 案件情報と合わない通知は「保留」にしてポイントを確定しない（判定中のまま。管理者が確認して扱いを決める）。
 *   何と突き合わせるかは ASP ごとの CampaignMatcher が決める
 * - 紹介報酬（機能仕様 15.3）と会員への成果のお知らせメール（6.4）も、ここで台帳と同じ状態にそろえる
 */
class ConversionLedger
{
    /** 成果の provider → 案件情報と突き合わせるクラス（保留の会員指定で突き合わせ直すときに使う） */
    public const MATCHERS = [
        'gf_rewards' => PostbackHandler::class,
        'adtrack' => KickbackHandler::class,
        'afb' => AfbPostbackHandler::class,
    ];

    public function __construct(private ReferralService $referrals, private MemberNoticeService $notices) {}

    /**
     * 通知1件を成果と台帳に反映する。
     *
     * $notice:
     * - points: 付与するポイント（承認で確定する数）
     * - external_user_id: 通知の会員ID（uid）
     * - attributes: conversions に入れるそのほかの列（external_campaign_id・campaign_name・net_cost・cv_at・authenticated_at・last_payload など）。
     *   cv_at・authenticated_at が null のときは前の値を残す
     * - entry: 入口（最初の通知で決める。あとの通知では変えない）
     *
     * $check(User $user, string $entry): [保留の理由（問題なければ null）, 案件情報のポイント数（null 可）]
     *
     * @param  array{points: int, external_user_id: string, attributes: array<string, mixed>, entry?: string}  $notice
     * @param  callable(User, string): array{0: ?string, 1: ?int}  $check
     * @return array{result: string, conversion: Conversion, user: ?User, hold_reason?: string, current_status?: string, conflict_status?: string}
     */
    public function record(string $provider, string $cvId, string $newStatus, ?User $user, array $notice, callable $check): array
    {
        return DB::transaction(function () use ($provider, $cvId, $newStatus, $user, $notice, $check) {
            $conversion = Conversion::query()
                ->where('provider', $provider)
                ->where('cv_id', $cvId)
                ->lockForUpdate()
                ->first();

            if ($conversion && $conversion->status !== Conversion::STATUS_PENDING) {
                if ($newStatus !== Conversion::STATUS_PENDING && $newStatus !== $conversion->status) {
                    // 承認で確定した成果に否認（取り消し）が来た、またはその逆。台帳は変えずに記録し、管理者が確かめる。
                    // 未承認の通知は、遅れて届いたリトライとみなして記録しない
                    if ($conversion->conflict_status !== $newStatus) {
                        $conversion->forceFill(['conflict_status' => $newStatus, 'conflict_at' => now()])->save();
                    }

                    return [
                        'result' => 'status_conflict',
                        'conversion' => $conversion,
                        'user' => $conversion->user,
                        'current_status' => $conversion->status,
                        'conflict_status' => $newStatus,
                    ];
                }

                // 承認・否認が確定した成果への再通知（リトライなど）。何も変えずに前回と同じ結果を返す
                return ['result' => 'duplicate', 'conversion' => $conversion, 'user' => $conversion->user];
            }

            if ($conversion && $conversion->status === $newStatus) {
                return ['result' => 'duplicate', 'conversion' => $conversion, 'user' => $conversion->user];
            }

            // 管理者が会員を指定して付けた成果は、通知の会員IDで探し直さない（会員不明の保留の解除。機能仕様 6.5）
            if ($conversion?->user_id) {
                $user = User::find($conversion->user_id);
            }

            $conversion ??= new Conversion(['provider' => $provider, 'cv_id' => $cvId]);

            // 入口は最初の通知で決める（あとの通知で値が変わっても、最初の判定を保つ）
            $entry = $conversion->exists ? ($conversion->entry ?? Conversion::ENTRY_LIST) : ($notice['entry'] ?? Conversion::ENTRY_LIST);
            [$holdReason, $expectedPoints] = $user ? $check($user, $entry) : ['unknown_user', null];

            // 一度保留にした成果は、あとの通知で条件が合っても自動では解除しない（管理者が確認する）。
            // 否認はポイントが動かないので保留にしない
            $holdReason = $conversion->hold_reason
                ?? ($newStatus === Conversion::STATUS_REJECTED ? null : $holdReason);

            $attributes = $notice['attributes'];
            foreach (['cv_at', 'authenticated_at'] as $date) {
                $attributes[$date] = ($attributes[$date] ?? null) ?? $conversion->{$date};
            }

            $conversion->fill($attributes + [])->fill([
                'user_id' => $user?->id,
                'external_user_id' => $notice['external_user_id'],
                'entry' => $entry,
                'status' => $newStatus,
                'hold_reason' => $holdReason,
                'held_at' => $holdReason ? ($conversion->held_at ?? now()) : null,
                'points' => $notice['points'],
                'expected_points' => $expectedPoints ?? $conversion->expected_points,
            ])->save();

            if (! $user) {
                return ['result' => 'unknown_user', 'conversion' => $conversion, 'user' => null, 'hold_reason' => 'unknown_user'];
            }

            if ($user->status === User::STATUS_WITHDRAWN) {
                return ['result' => 'withdrawn_user', 'conversion' => $conversion, 'user' => $user];
            }

            $this->syncPointTransaction($conversion, $user);
            // 紹介した人への紹介報酬も、成果の台帳と同じ状態にそろえる（機能仕様 15.3）
            $this->referrals->syncForConversion($conversion);
            $this->queueNotice($conversion);

            if ($conversion->isHeld()) {
                return ['result' => 'held', 'conversion' => $conversion, 'user' => $user, 'hold_reason' => $conversion->hold_reason];
            }

            return [
                'result' => match ($newStatus) {
                    Conversion::STATUS_APPROVED => 'granted',
                    Conversion::STATUS_PENDING => 'pending',
                    Conversion::STATUS_REJECTED => 'rejected',
                },
                'conversion' => $conversion,
                'user' => $user,
            ];
        });
    }

    /**
     * 管理者が確認した保留を解除する。ASP 側の状態（承認なら確定、未承認なら判定中、否認なら否認）を台帳に反映する。
     * 会員が見つからない・退会済みの成果は付与先がないので解除できない（会員不明は assignMemberAndRelease で会員を付ける）。
     *
     * @return array{conversion: Conversion, transaction_status: string} 解除後の成果と台帳の状態
     *
     * @throws \RuntimeException 解除できないとき
     */
    public function releaseHold(int $conversionId): array
    {
        return DB::transaction(function () use ($conversionId) {
            $conversion = Conversion::query()->lockForUpdate()->find($conversionId);

            if (! $conversion) {
                throw new \RuntimeException('成果が見つかりません。');
            }
            if (! $conversion->isHeld()) {
                throw new \RuntimeException('この成果は保留になっていません。');
            }

            $user = $conversion->user_id ? User::query()->lockForUpdate()->find($conversion->user_id) : null;
            if (! $user) {
                throw new \RuntimeException('付与先の会員が見つからないため解除できません。会員を指定して解除してください。');
            }
            if ($user->status === User::STATUS_WITHDRAWN) {
                throw new \RuntimeException('退会済みの会員の成果は解除できません。');
            }

            $conversion->forceFill(['hold_reason' => null])->save();
            $this->syncPointTransaction($conversion, $user);
            $this->referrals->syncForConversion($conversion);
            // 保留中は送っていないので、解除した時点の状態で送る（機能仕様 6.4）
            $this->queueNotice($conversion);

            return [
                'conversion' => $conversion,
                'transaction_status' => $conversion->pointTransaction()->value('status'),
            ];
        });
    }

    /**
     * 会員不明で保留にした成果に、管理者が確認した会員を付けて保留を解除する（機能仕様 6.5）。
     * 会員を付けたうえで案件情報と突き合わせ直し、合わなければその理由で保留のまま残す（もう一度確認してから解除する）。
     *
     * @return array{conversion: Conversion, released: bool, transaction_status: ?string}
     *
     * @throws \RuntimeException 付けられないとき
     */
    public function assignMemberAndRelease(int $conversionId, User $member): array
    {
        return DB::transaction(function () use ($conversionId, $member) {
            $conversion = Conversion::query()->lockForUpdate()->find($conversionId);

            if (! $conversion) {
                throw new \RuntimeException('成果が見つかりません。');
            }
            if ($conversion->hold_reason !== 'unknown_user' || $conversion->user_id !== null) {
                throw new \RuntimeException('会員不明で保留になっている成果ではありません。');
            }

            $user = User::query()->lockForUpdate()->find($member->id);
            if (! $user) {
                throw new \RuntimeException('会員が見つかりません。');
            }
            if ($user->status === User::STATUS_WITHDRAWN) {
                throw new \RuntimeException('退会済みの会員には付けられません。');
            }

            [$holdReason, $expectedPoints] = $this->matcherFor($conversion->provider)->recheck($conversion);
            if ($conversion->status === Conversion::STATUS_REJECTED) {
                $holdReason = null; // 否認はポイントが動かないので保留にしない（record と同じ）
            }

            $conversion->forceFill([
                'user_id' => $user->id,
                'hold_reason' => $holdReason,
                'held_at' => $holdReason ? $conversion->held_at : null,
                'expected_points' => $expectedPoints ?? $conversion->expected_points,
            ])->save();

            $this->syncPointTransaction($conversion, $user);
            $this->referrals->syncForConversion($conversion);
            $this->queueNotice($conversion);

            return [
                'conversion' => $conversion,
                'released' => $holdReason === null,
                'transaction_status' => $conversion->pointTransaction()->value('status'),
            ];
        });
    }

    /**
     * 確定後に違う状態の通知が届いた成果を「確認済み」にする。台帳は変えない（取り消す・付けるときは手動調整で行う）。
     *
     * @return array{conversion: Conversion, conflict_status: string}
     *
     * @throws \RuntimeException 確認待ちでないとき
     */
    public function resolveConflict(int $conversionId): array
    {
        return DB::transaction(function () use ($conversionId) {
            $conversion = Conversion::query()->lockForUpdate()->find($conversionId);

            if (! $conversion || ! $conversion->hasConflict()) {
                throw new \RuntimeException('この成果に確認待ちの通知はありません。');
            }

            $conflictStatus = $conversion->conflict_status;
            $conversion->forceFill(['conflict_status' => null, 'conflict_at' => null])->save();

            return ['conversion' => $conversion, 'conflict_status' => $conflictStatus];
        });
    }

    /**
     * 会員に成果の状態を知らせる。サイトの個別のお知らせ（機能仕様 11.1.1）は台帳と同じトランザクションで残し、
     * 成果のお知らせメール（6.4）はキューに入れる。台帳の記録がコミットされてから動かし、
     * メールの失敗で ASP への応答や台帳を変えない。送るかどうか（保留・0ポイント・送信済みなど）はジョブが決める。
     * 成果の状態を変える処理を足したら、これを通す。
     */
    public function queueNotice(Conversion $conversion): void
    {
        $this->notices->conversionChanged($conversion);

        if (SendConversionNotice::shouldNotify($conversion)) {
            SendConversionNotice::dispatch($conversion->id)->afterCommit();
        }
    }

    private function matcherFor(string $provider): CampaignMatcher
    {
        $class = self::MATCHERS[$provider] ?? null;
        if ($class === null) {
            throw new \RuntimeException("この ASP（{$provider}）の成果は突き合わせ直せません。");
        }

        return app($class);
    }

    private function syncPointTransaction(Conversion $conversion, User $user): void
    {
        $status = match ($conversion->status) {
            // 保留中は承認の通知が来ても確定しない（判定中のまま）
            Conversion::STATUS_APPROVED => $conversion->isHeld() ? PointTransaction::STATUS_PENDING : PointTransaction::STATUS_CONFIRMED,
            Conversion::STATUS_PENDING => PointTransaction::STATUS_PENDING,
            Conversion::STATUS_REJECTED => PointTransaction::STATUS_REJECTED,
        };

        $transaction = PointTransaction::firstOrNew(['conversion_id' => $conversion->id]);
        $transaction->fill([
            'user_id' => $user->id,
            'type' => PointTransaction::TYPE_CONVERSION,
            'status' => $status,
            'points' => $conversion->points,
            'description' => trim(($conversion->campaign_name ?? '').' '.($conversion->cv_action_name ?? '')) ?: null,
            'confirmed_at' => $status === PointTransaction::STATUS_CONFIRMED ? now() : null,
        ])->save();
    }
}
