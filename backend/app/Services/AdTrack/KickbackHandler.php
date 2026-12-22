<?php

namespace App\Services\AdTrack;

use App\Models\Campaign;
use App\Models\Conversion;
use App\Models\User;
use App\Services\Campaigns\ManualCampaigns;
use App\Services\Conversions\CampaignMatcher;
use App\Services\Conversions\ConversionLedger;
use Carbon\CarbonImmutable;

/**
 * AD.TRACK（セレス）のキックバック（成果通知）を処理する（機能仕様 6.6）。
 *
 * - 通知の種類は URL の末尾（auto / pending / approved / rejected）で分ける。status パラメータは使わない
 * - 署名はない（AD.TRACK で入れられる値に署名がない）。守りは秘密の受信パス・送信元 IP（VerifyPostbackSource）と、ここでの突き合わせ
 * - 付与ポイント = price（ポイフォが受け取る報酬額、税抜）× インセンティブ率。1P 未満は切り捨て（機能仕様 5.4）
 * - 重複・状態遷移・台帳・紹介報酬・お知らせメールは ConversionLedger（ASP 共通）
 */
class KickbackHandler implements CampaignMatcher
{
    public const PROVIDER = 'adtrack';

    /** 受け取った時刻（KickbackReceiver が足す）。日時のない通知の代わりに使う */
    public const RECEIVED_AT_PARAM = '_received_at';

    /** URL の末尾 → 成果の状態と、その通知の日時の項目（なければ受け取った時刻） */
    public const KINDS = [
        'auto' => ['status' => Conversion::STATUS_APPROVED, 'date' => 'date'],
        'pending' => ['status' => Conversion::STATUS_PENDING, 'date' => 'r_date'],
        'approved' => ['status' => Conversion::STATUS_APPROVED, 'date' => 'f_date'],
        'rejected' => ['status' => Conversion::STATUS_REJECTED, 'date' => 'f_date'],
    ];

    /** 受信ログのパラメータに足す、URL の末尾（再処理で使う） */
    public const KIND_PARAM = '_kind';

    public function __construct(private ConversionLedger $ledger) {}

    /**
     * 受信ログに残っているパラメータ（_kind 入り）を処理する。result が invalid_params なら 400 を返す。
     *
     * @return array{result: string, hold_reason?: string, errors?: list<string>, current_status?: string, conflict_status?: string}
     */
    public function handle(array $params): array
    {
        $errors = self::validate($params);
        if ($errors !== []) {
            return ['result' => 'invalid_params', 'errors' => $errors];
        }

        $kind = self::KINDS[$params[self::KIND_PARAM]];
        $user = User::firstWhere('uid', (string) $params['suid']);
        // 日時は表示用で判定には使わないので、ない・読めないときは受け取った時刻にする（2026-12-22 テストで自動承認の通知に date が付かなかった）
        $date = self::parseDate($params[$kind['date']] ?? null)
            ?? self::parseDate($params[self::RECEIVED_AT_PARAM] ?? null)
            ?? CarbonImmutable::now();
        $campaign = self::campaignOf($params);
        $points = self::pointsOf($params, $campaign);

        $outcome = $this->ledger->record(self::PROVIDER, (string) $params['cv_id'], $kind['status'], $user, [
            'points' => $points,
            'external_user_id' => (string) $params['suid'],
            'entry' => Conversion::ENTRY_LIST,
            'attributes' => [
                'external_campaign_id' => substr((string) $params['xad'], 0, 64),
                'campaign_name' => $campaign?->name,
                'cv_action_id' => null,
                'cv_action_name' => null,
                'net_cost' => (float) $params['price'],
                // 発生（pending・auto）の日時が成果の日時、承認・否認（approved・rejected・auto）の日時が判定の日時
                'cv_at' => in_array($params[self::KIND_PARAM], ['auto', 'pending'], true) ? $date : null,
                'authenticated_at' => in_array($params[self::KIND_PARAM], ['auto', 'approved', 'rejected'], true) ? $date : null,
                'last_payload' => $params,
            ],
        ], fn (User $user, string $entry) => $this->check($params, $points));

        unset($outcome['conversion'], $outcome['user']);

        return $outcome;
    }

    /** 会員不明の保留に会員を付けたとき、保存してある通知で突き合わせ直す（ConversionLedger から呼ぶ） */
    public function recheck(Conversion $conversion): array
    {
        return $this->check($conversion->last_payload ?? [], (int) $conversion->points);
    }

    /** 受信ログのパラメータから、通知の状態を返す（URL の末尾が知らない値なら null） */
    public static function statusOf(array $params): ?string
    {
        return self::KINDS[$params[self::KIND_PARAM] ?? '']['status'] ?? null;
    }

    /**
     * 必須項目と形式（400 にするもの）。
     *
     * @return list<string> 足りない・読めない項目
     */
    public static function validate(array $params): array
    {
        $kind = self::KINDS[$params[self::KIND_PARAM] ?? ''] ?? null;
        if ($kind === null) {
            return ['URL の末尾'];
        }

        $errors = [];
        foreach (['suid' => 300, 'sad' => 50, 'xad' => 64, 'cv_id' => 128] as $key => $max) {
            $value = $params[$key] ?? null;
            if (! is_scalar($value) || trim((string) $value) === '' || strlen((string) $value) > $max) {
                $errors[] = $key;
            }
        }
        if (! ctype_digit((string) ($params['sad'] ?? ''))) {
            $errors[] = 'sad';
        }
        if (ManualCampaigns::toHundredths($params['price'] ?? null) === null) {
            $errors[] = 'price';
        }
        if (($params['retail'] ?? '') !== '' && ManualCampaigns::toHundredths($params['retail']) === null) {
            $errors[] = 'retail';
        }

        return array_values(array_unique($errors));
    }

    /** price × インセンティブ率（切り捨て）。率は案件ごとの率、なければ ASP 共通（案件が見つからないときも ASP 共通） */
    public static function pointsOf(array $params, ?Campaign $campaign = null): int
    {
        return ManualCampaigns::pointsFor(self::PROVIDER, $params['price'] ?? '0', $campaign?->incentive_rate);
    }

    /**
     * 案件情報との突き合わせ（機能仕様 6.6）。
     *
     * @return array{0: ?string, 1: ?int} [保留の理由（問題なければ null）, 案件情報のポイント数（定額案件のみ）]
     */
    private function check(array $params, int $points): array
    {
        $campaign = self::campaignOf($params);
        if (! $campaign || (string) $campaign->external_id !== (string) ($params['xad'] ?? '')) {
            return ['unknown_campaign', null];
        }

        $price = ManualCampaigns::toHundredths($params['price'] ?? null) ?? 0;
        $expected = null;

        if ($campaign->revenue_type === 'fixed_rate') {
            // 定率: price が 購入額 × 登録した率 を超えないこと（購入額がない通知は確かめられない）
            $retail = ManualCampaigns::toHundredths($params['retail'] ?? null);
            $rate = ManualCampaigns::toHundredths($campaign->reward_rate) ?? 0; // 0.01% 単位
            if ($retail !== null && $price * 10000 > $retail * $rate) {
                return ['amount_over_limit', null];
            }
        } else {
            // 定額: price が登録した報酬額と同じこと
            $expected = (int) $campaign->max_points;
            if ($price !== (ManualCampaigns::toHundredths($campaign->reward_amount) ?? -1)) {
                return ['amount_mismatch', $expected];
            }
        }

        $cap = (int) config('poifo.adtrack.max_points_per_conversion');
        if ($cap > 0 && $points > $cap) {
            return ['amount_over_cap', $expected];
        }

        return [null, $expected];
    }

    private static function campaignOf(array $params): ?Campaign
    {
        $id = (string) ($params['sad'] ?? '');

        return ctype_digit($id)
            ? Campaign::query()->where('provider', self::PROVIDER)->whereKey((int) $id)->first()
            : null;
    }

    /**
     * 日時を読む。書式・タイムゾーンはセレスに確認中（機能仕様 14章 #34）。オフセットがなければ日本時間として読む。
     * 「20261217103000」のような区切りなしも読む
     */
    public static function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }
        $value = trim((string) $value);
        $tz = config('app.timezone');

        try {
            if (preg_match('/^\d{14}$/', $value)) {
                return CarbonImmutable::createFromFormat('YmdHis', $value, $tz) ?: null;
            }
            if (ctype_digit($value)) {
                return null; // UNIX 時刻などは書式が分かるまで読まない
            }

            return CarbonImmutable::parse($value, $tz)->setTimezone($tz);
        } catch (\Throwable) {
            return null;
        }
    }
}
