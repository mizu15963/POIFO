<?php

namespace App\Services\GfRewards;

use App\Jobs\SendConversionNotice;
use App\Models\Campaign;
use App\Models\Conversion;
use App\Models\PointTransaction;
use App\Models\User;
use App\Services\Referrals\ReferralService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * GF Rewards の成果通知（ポストバック）を処理する。
 *
 * - hash（HMAC-SHA256）を検証する
 * - cv_id で重複・状態遷移を管理する（未承認 → 承認／否認。確定後の変更は受け付けない）
 *   確定後に違う状態（承認 ⇔ 否認）の通知が来たら、台帳は変えずに conversions.conflict_status に記録して管理者が確かめる
 * - 未承認は「判定中」、承認で「確定」、否認で「否認」としてポイント台帳に反映する
 * - 会員・案件・成果地点が見つからない、またはポイント数が案件APIで取得済みの値と合わない通知は
 *   「保留」にしてポイントを確定しない（判定中のまま。管理者が確認して扱いを決める）
 * - オファーウォール経由（media_session_1=ow）の成果は率が違うので、案件APIの額を率の比で直してから比べる
 *
 * 応答コード（ASP に返す本文）: 0 = ポイント未付与 / 1 = ポイント付与 / 2 = 未付与（退会ユーザー）
 */
class PostbackHandler
{
    public function __construct(private ReferralService $referrals) {}

    public const RESPONSE_NOT_GRANTED = 0;

    public const RESPONSE_GRANTED = 1;

    public const RESPONSE_WITHDRAWN = 2;

    private const CV_STATUS_MAP = [
        0 => Conversion::STATUS_PENDING,
        1 => Conversion::STATUS_APPROVED,
        2 => Conversion::STATUS_REJECTED,
    ];

    public function verifyHash(array $params): bool
    {
        $key = (string) config('poifo.gf_rewards.api_key');
        $hash = $params['hash'] ?? null;

        if ($key === '' || ! is_string($hash)) {
            return false;
        }

        return hash_equals(self::hash($key, $params), strtolower($hash));
    }

    /** 「user_id:cv_action_id:cv_datetime」を API キーで HMAC-SHA256 した16進小文字 */
    public static function hash(string $key, array $params): string
    {
        $message = implode(':', [
            (string) ($params['user_id'] ?? ''),
            (string) ($params['cv_action_id'] ?? ''),
            (string) ($params['cv_datetime'] ?? ''),
        ]);

        return hash_hmac('sha256', $message, $key);
    }

    /**
     * ハッシュ検証済みのパラメータを処理する。
     *
     * @return array{result: string, response: int, hold_reason?: string, current_status?: string, conflict_status?: string}
     */
    public function handle(array $params): array
    {
        $cvId = (string) ($params['cv_id'] ?? '');
        $newStatus = self::statusOf($params);

        if ($cvId === '' || $newStatus === null || ! isset($params['user_id'])) {
            return ['result' => 'invalid_params', 'response' => self::RESPONSE_NOT_GRANTED];
        }

        $user = User::firstWhere('uid', (string) $params['user_id']);
        $points = max(0, (int) floor((float) ($params['incentive_amount'] ?? 0)));

        return DB::transaction(function () use ($params, $cvId, $newStatus, $user, $points) {
            $conversion = Conversion::query()
                ->where('provider', 'gf_rewards')
                ->where('cv_id', $cvId)
                ->lockForUpdate()
                ->first();

            if ($conversion && $conversion->status !== Conversion::STATUS_PENDING) {
                $response = $this->responseFor($conversion->status, $conversion->user, $conversion->isHeld());

                if ($newStatus !== Conversion::STATUS_PENDING && $newStatus !== $conversion->status) {
                    // 承認で確定した成果に否認（取り消し）が来た、またはその逆。台帳は変えずに記録し、管理者が確かめる。
                    // 未承認の通知は、遅れて届いたリトライとみなして記録しない
                    if ($conversion->conflict_status !== $newStatus) {
                        $conversion->forceFill(['conflict_status' => $newStatus, 'conflict_at' => now()])->save();
                    }

                    return [
                        'result' => 'status_conflict',
                        'response' => $response,
                        'current_status' => $conversion->status,
                        'conflict_status' => $newStatus,
                    ];
                }

                // 承認・否認が確定した成果への再通知（リトライなど）。何も変えずに前回と同じ結果を返す
                return ['result' => 'duplicate', 'response' => $response];
            }

            if ($conversion && $conversion->status === $newStatus) {
                return ['result' => 'duplicate', 'response' => $this->responseFor($newStatus, $conversion->user, $conversion->isHeld())];
            }

            // 管理者が会員を指定して付けた成果は、通知の会員IDで探し直さない（会員不明の保留の解除。機能仕様 6.5）
            if ($conversion?->user_id) {
                $user = User::find($conversion->user_id);
            }

            $conversion ??= new Conversion(['provider' => 'gf_rewards', 'cv_id' => $cvId]);

            // 入口は最初の通知で決める（あとの通知で値が変わっても、最初の判定を保つ）
            $entry = $conversion->exists ? $conversion->entry : self::entryOf($params);
            [$holdReason, $expectedPoints] = $user
                ? $this->checkAgainstCampaign($params, $points, $entry)
                : ['unknown_user', null];

            // 一度保留にした成果は、あとの通知で条件が合っても自動では解除しない（管理者が確認する）。
            // 否認はポイントが動かないので保留にしない
            $holdReason = $conversion->hold_reason
                ?? ($newStatus === Conversion::STATUS_REJECTED ? null : $holdReason);

            $conversion->fill([
                'user_id' => $user?->id,
                'external_user_id' => (string) $params['user_id'],
                'entry' => $entry,
                'external_campaign_id' => $params['campaign_id'] ?? null,
                'campaign_name' => $params['campaign_name'] ?? null,
                'cv_action_id' => $params['cv_action_id'] ?? null,
                'cv_action_name' => $params['cv_action_name'] ?? null,
                'status' => $newStatus,
                'hold_reason' => $holdReason,
                'held_at' => $holdReason ? ($conversion->held_at ?? now()) : null,
                'points' => $points,
                'expected_points' => $expectedPoints ?? $conversion->expected_points,
                'net_cost' => isset($params['net_cost']) ? (float) $params['net_cost'] : null,
                'cv_at' => self::parseDate($params['cv_datetime'] ?? null),
                'authenticated_at' => self::parseDate($params['cv_authenticated_datetime'] ?? null),
                'last_payload' => $params,
            ])->save();

            if (! $user) {
                return ['result' => 'unknown_user', 'response' => self::RESPONSE_NOT_GRANTED, 'hold_reason' => 'unknown_user'];
            }

            if ($user->status === User::STATUS_WITHDRAWN) {
                return ['result' => 'withdrawn_user', 'response' => self::RESPONSE_WITHDRAWN];
            }

            $this->syncPointTransaction($conversion, $user);
            // 紹介した人への紹介報酬も、成果の台帳と同じ状態にそろえる（機能仕様 15.3）
            $this->referrals->syncForConversion($conversion);
            $this->queueNotice($conversion);

            if ($conversion->isHeld()) {
                return ['result' => 'held', 'response' => self::RESPONSE_NOT_GRANTED, 'hold_reason' => $conversion->hold_reason];
            }

            return [
                'result' => match ($newStatus) {
                    Conversion::STATUS_APPROVED => 'granted',
                    Conversion::STATUS_PENDING => 'pending',
                    Conversion::STATUS_REJECTED => 'rejected',
                },
                'response' => $this->responseFor($newStatus, $user),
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

            [$holdReason, $expectedPoints] = $this->checkAgainstCampaign($conversion->last_payload ?? [], (int) $conversion->points, $conversion->entry ?? Conversion::ENTRY_LIST);
            if ($conversion->status === Conversion::STATUS_REJECTED) {
                $holdReason = null; // 否認はポイントが動かないので保留にしない（handle と同じ）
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

    /** 通知の cv_status を成果の状態にする（知らない値は null） */
    public static function statusOf(array $params): ?string
    {
        return self::CV_STATUS_MAP[(int) ($params['cv_status'] ?? -1)] ?? null;
    }

    /**
     * 入口（機能仕様 4.8）。/go/ は media_session_1=list、オファーウォールは media_session_1=ow を付けて送り、
     * 成果通知でそのまま返ってくる。値がない・知らない値は案件一覧として扱う（案件情報との突き合わせをする安全側）。
     */
    public static function entryOf(array $params): string
    {
        return ($params['media_session_1'] ?? null) === Conversion::ENTRY_OFFERWALL
            ? Conversion::ENTRY_OFFERWALL
            : Conversion::ENTRY_LIST;
    }

    /**
     * 通知の案件・成果地点・ポイント数を、案件APIで取得済みの情報と突き合わせる。
     *
     * 案件APIの額は案件一覧の率で計算されている。オファーウォール経由（ow）の成果は率が違うので、
     * 案件APIの額を「オファーウォールの率 ÷ 案件一覧の率」で直してから比べる（機能仕様 6章）。
     * 同じ案件が両方の入口に載るので、取り込んでいない案件・成果地点は入口に関係なく保留にする。
     *
     * @return array{0: ?string, 1: ?int} [保留の理由（問題なければ null）, 案件情報のポイント数（定額案件のみ。ow は比で直した値）]
     */
    private function checkAgainstCampaign(array $params, int $points, string $entry): array
    {
        $campaign = Campaign::query()
            ->where('provider', 'gf_rewards')
            ->where('external_id', (string) ($params['campaign_id'] ?? ''))
            ->first();

        if (! $campaign) {
            return ['unknown_campaign', null];
        }

        $action = collect($campaign->conversion_actions ?? [])
            ->first(fn ($a) => is_array($a) && (string) ($a['conversion_action_id'] ?? '') === (string) ($params['cv_action_id'] ?? ''));

        if (! $action) {
            return ['unknown_action', null];
        }

        // 率の比（分子 / 分母）。案件一覧からの成果は 1 / 1。浮動小数を避けて整数のまま比べる
        [$numerator, $denominator] = $entry === Conversion::ENTRY_OFFERWALL
            ? [max(0, (int) config('poifo.gf_rewards.incentive_rate_offerwall')), max(1, (int) config('poifo.gf_rewards.incentive_rate_list'))]
            : [1, 1];

        $amount = $action['incentive']['amount'] ?? null;

        // 定額案件: 成果地点のポイント数（ow は比で直した値）と一致すること。
        // ow は GF Rewards の端数の丸め方が分からないので ±1P までは一致とみなす
        if ($amount !== null) {
            $listPoints = (int) floor((float) $amount);
            $expected = intdiv($listPoints * $numerator * 2 + $denominator, $denominator * 2); // 四捨五入
            $tolerance = $entry === Conversion::ENTRY_OFFERWALL ? $denominator : 0;
            $matches = abs($points * $denominator - $listPoints * $numerator) <= $tolerance;

            return [$matches ? null : 'amount_mismatch', $expected];
        }

        // 定率案件: 金額が決まっていないので、上限（ow は比で直した値）を超えていないことだけ確かめる
        $limit = $action['incentive_cost_limit'] ?? null;

        return [$limit !== null && $points * $denominator > (int) $limit * $numerator ? 'amount_over_limit' : null, null];
    }

    /**
     * 会員への成果のお知らせメール（機能仕様 6.4）をキューに入れる。台帳の記録がコミットされてから動かし、
     * メールの失敗で ASP への応答や台帳を変えない。送るかどうか（保留・0ポイント・送信済みなど）はジョブが決める。
     */
    private function queueNotice(Conversion $conversion): void
    {
        if (SendConversionNotice::shouldNotify($conversion)) {
            SendConversionNotice::dispatch($conversion->id)->afterCommit();
        }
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

    /**
     * ASP に返す本文。承認でポイントを確定したときだけ 1（付与）。判定中・否認・保留は 0、退会者は 2。
     * 停止中の会員の成果も台帳には記録する（調査のあとで運営が扱いを決める）。
     */
    private function responseFor(string $status, ?User $user, bool $held = false): int
    {
        if (! $user) {
            return self::RESPONSE_NOT_GRANTED;
        }

        if ($user->status === User::STATUS_WITHDRAWN) {
            return self::RESPONSE_WITHDRAWN;
        }

        return $status === Conversion::STATUS_APPROVED && ! $held ? self::RESPONSE_GRANTED : self::RESPONSE_NOT_GRANTED;
    }

    private static function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }
}
