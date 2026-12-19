<?php

namespace App\Services\GfRewards;

use App\Models\Campaign;
use App\Models\Conversion;
use App\Models\User;
use App\Services\Conversions\CampaignMatcher;
use App\Services\Conversions\ConversionLedger;
use Carbon\CarbonImmutable;

/**
 * GF Rewards の成果通知（ポストバック）を処理する。2026-12-04 に提携終了（受け口の IP 許可リストは空で全て拒否）。
 *
 * - hash（HMAC-SHA256）を検証する
 * - 重複・状態遷移・台帳への反映・紹介報酬・お知らせメールは ConversionLedger（ASP 共通）
 * - 会員・案件・成果地点が見つからない、またはポイント数が案件APIで取得済みの値と合わない通知は
 *   「保留」にしてポイントを確定しない（判定中のまま。管理者が確認して扱いを決める）
 * - オファーウォール経由（media_session_1=ow）の成果は率が違うので、案件APIの額を率の比で直してから比べる
 *
 * 応答コード（ASP に返す本文）: 0 = ポイント未付与 / 1 = ポイント付与 / 2 = 未付与（退会ユーザー）
 */
class PostbackHandler implements CampaignMatcher
{
    public function __construct(private ConversionLedger $ledger) {}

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
     * ハッシュ検証済みのパラメータを処理する。成果と台帳への反映は ConversionLedger（ASP 共通）が行い、
     * ここでは GF Rewards の項目の読み取り・案件情報との突き合わせ・応答コードを決める。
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

        $outcome = $this->ledger->record('gf_rewards', $cvId, $newStatus, $user, [
            'points' => $points,
            'external_user_id' => (string) $params['user_id'],
            'entry' => self::entryOf($params),
            'attributes' => [
                'external_campaign_id' => $params['campaign_id'] ?? null,
                'campaign_name' => $params['campaign_name'] ?? null,
                'cv_action_id' => $params['cv_action_id'] ?? null,
                'cv_action_name' => $params['cv_action_name'] ?? null,
                'net_cost' => isset($params['net_cost']) ? (float) $params['net_cost'] : null,
                'cv_at' => self::parseDate($params['cv_datetime'] ?? null),
                'authenticated_at' => self::parseDate($params['cv_authenticated_datetime'] ?? null),
                'last_payload' => $params,
            ],
        ], fn (User $user, string $entry) => $this->checkAgainstCampaign($params, $points, $entry));

        $conversion = $outcome['conversion'];
        $outcome['response'] = $this->responseFor($conversion->status, $outcome['user'], $conversion->isHeld());
        unset($outcome['conversion'], $outcome['user']);

        return $outcome;
    }

    /** 会員不明の保留に会員を付けたとき、保存してある通知で突き合わせ直す（ConversionLedger から呼ぶ） */
    public function recheck(Conversion $conversion): array
    {
        return $this->checkAgainstCampaign($conversion->last_payload ?? [], (int) $conversion->points, $conversion->entry ?? Conversion::ENTRY_LIST);
    }

    /** @see ConversionLedger::releaseHold() */
    public function releaseHold(int $conversionId): array
    {
        return $this->ledger->releaseHold($conversionId);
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
