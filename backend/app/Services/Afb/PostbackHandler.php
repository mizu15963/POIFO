<?php

namespace App\Services\Afb;

use App\Models\Campaign;
use App\Models\Conversion;
use App\Models\User;
use App\Services\Campaigns\ManualCampaigns;
use App\Services\Conversions\CampaignMatcher;
use App\Services\Conversions\ConversionLedger;
use App\Services\Conversions\RewardCheck;
use Carbon\CarbonImmutable;

/**
 * afb（株式会社フォーイット）のリアルタイムポストバック（成果通知）を処理する（機能仕様 6.7）。
 *
 * - 受信 URL は1本。通知の種類は judge（0 未承認／1 承認／9 非承認）で分ける
 * - 返ってくる自由な値は paid の1つだけなので、会員の uid と案件IDをつなげて入れる（paidFor）
 * - 署名はない。守りは秘密の受信パス・送信元 IP（VerifyPostbackSource）と、ここでの突き合わせ
 * - 付与ポイント = price（ポイフォが受け取る報酬額）× インセンティブ率（機能仕様 5.4）
 * - 重複・状態遷移・台帳・紹介報酬・お知らせメールは ConversionLedger（ASP 共通）
 */
class PostbackHandler implements CampaignMatcher
{
    public const PROVIDER = 'afb';

    /** judge → 成果の状態 */
    public const JUDGES = [
        '0' => Conversion::STATUS_PENDING,
        '1' => Conversion::STATUS_APPROVED,
        '9' => Conversion::STATUS_REJECTED,
    ];

    /** uid（ULID）の長さ。paid の先頭からこの長さが会員、残りが案件ID */
    private const UID_LENGTH = 26;

    public function __construct(private ConversionLedger $ledger) {}

    /** 計測リンクに付ける paid（半角英数だけが使える） */
    public static function paidFor(Campaign $campaign, User $user): string
    {
        return $user->uid.$campaign->id;
    }

    /**
     * paid を会員の uid と案件IDに分ける。こちらで作った形でなければ uid に全体を入れる（会員不明の保留になる）
     *
     * @return array{uid: string, campaign_id: ?int}
     */
    public static function parsePaid(string $paid): array
    {
        return preg_match('/^([0-9A-Za-z]{'.self::UID_LENGTH.'})([1-9]\d{0,17})$/', $paid, $m)
            ? ['uid' => $m[1], 'campaign_id' => (int) $m[2]]
            : ['uid' => $paid, 'campaign_id' => null];
    }

    /**
     * 受信ログに残っているパラメータを処理する。result が invalid_params なら 400 を返す。
     *
     * @return array{result: string, hold_reason?: string, errors?: list<string>, current_status?: string, conflict_status?: string}
     */
    public function handle(array $params): array
    {
        $errors = self::validate($params);
        if ($errors !== []) {
            return ['result' => 'invalid_params', 'errors' => $errors];
        }

        $status = self::JUDGES[(string) $params['judge']];
        $uid = self::parsePaid((string) $params['paid'])['uid'];
        $campaign = self::campaignOf($params);
        $points = self::pointsOf($params, $campaign);
        // 日時は表示用で判定には使わないので、ない・読めないときは受け取った時刻にする（AD.TRACK と同じ）
        $time = self::parseDate($params['time'] ?? null)
            ?? CarbonImmutable::parse($params[PostbackReceiver::RECEIVED_AT_PARAM] ?? 'now')->setTimezone(config('app.timezone'));
        $decided = $status !== Conversion::STATUS_PENDING;

        $outcome = $this->ledger->record(self::PROVIDER, (string) $params['u'], $status, User::firstWhere('uid', $uid), [
            'points' => $points,
            'external_user_id' => $uid,
            'entry' => Conversion::ENTRY_LIST,
            'attributes' => [
                'external_campaign_id' => (string) $params['adid'],
                'campaign_name' => $campaign?->name,
                'cv_action_id' => null,
                'cv_action_name' => null,
                'net_cost' => (float) $params['price'],
                // time は「成果の日時、またはステータスが変わった日時」。未承認なら成果の日時、承認・非承認なら判定の日時として扱う
                'cv_at' => $decided ? null : $time,
                'authenticated_at' => $decided ? (self::parseDate($params['judgetime'] ?? null) ?? $time) : null,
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

    /** 受信ログのパラメータから、通知の状態を返す（知らない値なら null） */
    public static function statusOf(array $params): ?string
    {
        return self::JUDGES[(string) ($params['judge'] ?? '')] ?? null;
    }

    /**
     * 必須項目と形式（400 にするもの）。amount は任意、日時（time・judgetime）はなくても受け付ける。
     *
     * @return list<string> 足りない・読めない項目
     */
    public static function validate(array $params): array
    {
        $errors = [];
        foreach (['paid' => 64, 'adid' => 64, 'u' => 128] as $key => $max) {
            $value = $params[$key] ?? null;
            if (! is_scalar($value) || trim((string) $value) === '' || strlen((string) $value) > $max) {
                $errors[] = $key;
            }
        }
        if (self::statusOf($params) === null) {
            $errors[] = 'judge';
        }
        if (ManualCampaigns::toHundredths($params['price'] ?? null) === null) {
            $errors[] = 'price';
        }
        if (($params['amount'] ?? '') !== '' && ManualCampaigns::toHundredths($params['amount']) === null) {
            $errors[] = 'amount';
        }

        return $errors;
    }

    /** price × インセンティブ率（切り捨て）。率は案件ごとの率、なければ ASP 共通 */
    private static function pointsOf(array $params, ?Campaign $campaign): int
    {
        return ManualCampaigns::pointsFor(self::PROVIDER, $params['price'] ?? '0', $campaign?->incentive_rate);
    }

    /** @return array{0: ?string, 1: ?int} [保留の理由（問題なければ null）, 案件情報のポイント数（定額案件のみ）] */
    private function check(array $params, int $points): array
    {
        $campaign = self::campaignOf($params);
        // paid は会員がリンクを書き換えられるので、afb が入れる adid と案件の広告ID が合うことを必ず確かめる
        if (! $campaign || (string) $campaign->external_id !== (string) ($params['adid'] ?? '')) {
            return ['unknown_campaign', null];
        }

        return RewardCheck::check($campaign, $params['price'] ?? null, $params['amount'] ?? null, $points, (int) config('poifo.afb.max_points_per_conversion'));
    }

    private static function campaignOf(array $params): ?Campaign
    {
        $id = self::parsePaid((string) ($params['paid'] ?? ''))['campaign_id'];

        return $id === null ? null : Campaign::query()->where('provider', self::PROVIDER)->whereKey($id)->first();
    }

    /** 「yyyy-mm-dd hh:mm:ss」を日本時間として読む（資料の書式。タイムゾーンの記載はない） */
    private static function parseDate(mixed $value): ?CarbonImmutable
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return CarbonImmutable::hasFormat($value, 'Y-m-d H:i:s')
            ? CarbonImmutable::createFromFormat('Y-m-d H:i:s', $value, config('app.timezone'))
            : null;
    }
}
