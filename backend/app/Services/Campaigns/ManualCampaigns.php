<?php

namespace App\Services\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignCategory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * 管理画面（1件ずつの登録・編集、CSV）で登録する案件。AD.TRACK・自社（機能仕様 4.9）。
 *
 * - 会員に見せるポイントは「報酬額 × インセンティブ率」で計算して max_points と conversion_actions に入れる（機能仕様 5.4）。
 *   一覧・詳細の API は GF Rewards の案件と同じ列を見るだけで済む
 * - 成果地点は1つ（AD.TRACK の通知に成果地点の区別がないため）
 * - 運営の表示設定（is_hidden・is_invite_only・is_featured・sort_order・特集の印・紹介報酬）はここでは変えない
 * - 金額は文字列のまま整数（銭・0.01%単位）にして計算する（浮動小数で計算しない）
 */
class ManualCampaigns
{
    public const REVENUE_TYPES = ['fixed_amount' => '定額', 'fixed_rate' => '定率'];

    public const STATUSES = ['started' => '掲載中', 'paused' => '停止'];

    public const PLATFORMS = ['ios', 'android', 'web', 'others'];

    /** 成果地点は1つなので、決まった ID を入れておく */
    public const ACTION_ID = 'main';

    /** @return array<string, array{name: string, incentive_rate: float, link_params: string, requires_external_id: bool}> */
    public static function providers(): array
    {
        return (array) config('poifo.providers', []);
    }

    public static function isManual(?string $provider): bool
    {
        return $provider !== null && array_key_exists($provider, self::providers());
    }

    public static function providerName(?string $provider): string
    {
        return self::providers()[$provider]['name'] ?? match ($provider) {
            'gf_rewards' => 'GF Rewards',
            DummyCampaigns::PROVIDER => 'ダミー',
            default => (string) $provider,
        };
    }

    /**
     * インセンティブ率（%）を 0.01% 単位の整数で（60% → 6000）。案件ごとの率（campaigns.incentive_rate）があればそれ、
     * なければ ASP 共通の率（2026-12-20 yamada: 案件ごとに変えられるように）
     */
    public static function incentiveRateBasis(string $provider, mixed $campaignRate = null): int
    {
        if ($campaignRate !== null && $campaignRate !== '') {
            return self::toHundredths($campaignRate) ?? 0;
        }

        return (int) round(((float) (self::providers()[$provider]['incentive_rate'] ?? 0)) * 100);
    }

    /** 「1234.5」のような10進の文字列を 0.01 単位の整数にする（1234.5 → 123450）。読めなければ null */
    public static function toHundredths(mixed $value): ?int
    {
        $value = trim((string) $value);
        if (! preg_match('/^(\d{1,10})(?:\.(\d{1,2}))?$/', $value, $m)) {
            return null;
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    /** 報酬額（円）× インセンティブ率 のポイント（1P 未満は切り捨て） */
    public static function pointsFor(string $provider, mixed $amount, mixed $campaignRate = null): int
    {
        $hundredths = self::toHundredths($amount) ?? 0;

        return intdiv($hundredths * self::incentiveRateBasis($provider, $campaignRate), 100 * 10000);
    }

    /** 報酬率（%）× インセンティブ率 の、会員に見せる率（%。小数第1位まで切り捨て） */
    public static function memberRateFor(string $provider, mixed $rate, mixed $campaignRate = null): float
    {
        $hundredths = self::toHundredths($rate) ?? 0;          // 5.00% → 500
        $member = intdiv($hundredths * self::incentiveRateBasis($provider, $campaignRate), 10000); // 0.01% 単位

        return intdiv($member, 10) / 10;
    }

    /** ポイフォのカテゴリの名前（A18、機能仕様 4.7） */
    public static function categories(): array
    {
        return CampaignCategory::query()->orderBy('name')->pluck('name')->all();
    }

    /**
     * 入力のチェック。$campaign は編集する案件（新規は null）。
     *
     * @return array<string, mixed>
     */
    public static function rules(?Campaign $campaign = null, ?string $provider = null): array
    {
        $requiresExternalId = (bool) (self::providers()[$provider]['requires_external_id'] ?? true);

        return [
            'provider' => ['required', Rule::in(array_keys(self::providers()))],
            'external_id' => [
                $requiresExternalId ? 'required' : 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.\-]+$/',
                Rule::unique('campaigns', 'external_id')->where('provider', $provider)->ignore($campaign?->id),
            ],
            'click_url' => ['required', 'string', 'max:2048', 'url:https,http'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'conversion_condition' => ['nullable', 'string', 'max:5000'],
            'category' => ['required', 'string', Rule::in(self::categories())],
            'platform' => ['nullable', Rule::in(self::PLATFORMS)],
            'icon_url' => ['nullable', 'string', 'max:1024', 'url:https,http'],
            'revenue_type' => ['required', Rule::in(array_keys(self::REVENUE_TYPES))],
            'reward' => ['required', 'regex:/^\d{1,10}(\.\d{1,2})?$/',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if ((self::toHundredths($value) ?? 0) <= 0) {
                        $fail('報酬額は0より大きい数を入れてください。');
                    }
                }],
            // 案件ごとのインセンティブ率（%）。空なら ASP 共通の率
            'incentive_rate' => ['nullable', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            // サイト内で達成したら自動でポイントを付ける自社案件（機能仕様 4.10）
            'auto_reward' => ['nullable', Rule::in(array_keys(OwnCampaignRewards::TRIGGERS))],
            'external_status' => ['required', Rule::in(array_keys(self::STATUSES))],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
        ];
    }

    public static function attributeNames(): array
    {
        return [
            'provider' => 'ASP', 'external_id' => '広告ID', 'click_url' => '計測リンク', 'name' => '案件名',
            'description' => '説明', 'conversion_condition' => '成果条件', 'category' => 'カテゴリ', 'platform' => '対象端末',
            'icon_url' => 'アイコンURL', 'revenue_type' => '報酬の種類', 'reward' => '報酬額', 'incentive_rate' => 'インセンティブ率', 'auto_reward' => '自動付与', 'external_status' => '掲載状態',
            'starts_at' => '掲載開始', 'ends_at' => '掲載終了',
        ];
    }

    /**
     * 入力をチェックする。定率の報酬率は100%まで。
     *
     * @return array{0: array<string, mixed>, 1: list<string>} [チェック済みの値, エラー]
     */
    public static function validate(array $input, ?Campaign $campaign = null): array
    {
        $provider = is_string($input['provider'] ?? null) ? $input['provider'] : null;
        $validator = Validator::make($input, self::rules($campaign, $provider), [
            'reward.regex' => '報酬額は数字で入れてください（小数は2桁まで、カンマなし）。',
            'category.in' => 'カテゴリは「カテゴリ」の画面にある名前から選んでください。',
            'incentive_rate.regex' => 'インセンティブ率は数字（%、小数は2桁まで）で入れてください。空なら ASP 共通の率です。',
        ], self::attributeNames());
        $validator->after(function ($v) use ($input) {
            if (($input['revenue_type'] ?? null) === 'fixed_rate' && (self::toHundredths($input['reward'] ?? '') ?? 0) > 10000) {
                $v->errors()->add('reward', '定率の報酬率は100%までです。');
            }
            if (($input['incentive_rate'] ?? null) !== null && ($input['incentive_rate'] ?? '') !== '' && (self::toHundredths($input['incentive_rate']) ?? 0) > 10000) {
                $v->errors()->add('incentive_rate', 'インセンティブ率は100%までです。');
            }
            if (($input['auto_reward'] ?? '') !== '' && $input['auto_reward'] !== null) {
                if (($input['provider'] ?? null) !== 'own' || ($input['revenue_type'] ?? null) !== 'fixed_amount') {
                    $v->errors()->add('auto_reward', '自動付与は、自社の定額の案件だけで使えます。');
                } elseif (self::pointsFor('own', $input['reward'] ?? '', $input['incentive_rate'] ?? null) < 1) {
                    $v->errors()->add('reward', '自動付与の案件は、会員に付くポイントが1P以上になるようにしてください。');
                }
            }
        });

        if ($validator->fails()) {
            return [[], $validator->errors()->all()];
        }

        return [$validator->validated(), []];
    }

    /**
     * チェック済みの値から campaigns に入れる列を作る（表示設定の列は含めない）。
     *
     * @param  array<string, mixed>  $data  validate() の戻り値
     * @return array<string, mixed>
     */
    public static function columns(array $data): array
    {
        $provider = $data['provider'];
        $fixed = $data['revenue_type'] === 'fixed_amount';
        $reward = number_format((self::toHundredths($data['reward']) ?? 0) / 100, 2, '.', '');
        $campaignRate = ($data['incentive_rate'] ?? '') !== '' ? number_format((self::toHundredths($data['incentive_rate']) ?? 0) / 100, 2, '.', '') : null;
        $points = $fixed ? self::pointsFor($provider, $reward, $campaignRate) : null;
        $memberRate = $fixed ? null : self::memberRateFor($provider, $reward, $campaignRate);

        return [
            'provider' => $provider,
            'external_id' => ($data['external_id'] ?? '') !== '' ? $data['external_id'] : null,
            'click_url' => $data['click_url'],
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'conversion_condition' => $data['conversion_condition'] ?? null,
            // ポイフォのカテゴリに直接つなぐ。category（ASP のカテゴリ名）は案件一覧 API の ASP だけが使う（機能仕様 4.7）
            'category_id' => CampaignCategory::where('name', $data['category'])->value('id'),
            'category' => null,
            'platform' => $data['platform'] ?? null,
            'user_platforms' => ($data['platform'] ?? null) ? [$data['platform']] : [],
            'icon_url' => $data['icon_url'] ?? null,
            'revenue_type' => $data['revenue_type'],
            'reward_amount' => $fixed ? $reward : null,
            'reward_rate' => $fixed ? null : $reward,
            'incentive_rate' => $campaignRate,
            'auto_reward' => $data['auto_reward'] ?? null,
            'max_points' => $points,
            'external_status' => $data['external_status'],
            'starts_at' => self::date($data['starts_at'] ?? null),
            'ends_at' => self::date($data['ends_at'] ?? null),
            'conversion_actions' => [[
                'conversion_action_id' => self::ACTION_ID,
                'name' => OwnCampaignRewards::TRIGGERS[$data['auto_reward'] ?? ''] ?? '成果条件の達成',
                'description' => null,
                'incentive' => ['unit_name' => 'ポイント', 'amount' => $points, 'rate' => $memberRate],
                'approve_conversion_limit_days' => null,
            ]],
        ];
    }

    /** 1件を登録・更新する（表示設定は変えない） */
    public function save(?Campaign $campaign, array $data): Campaign
    {
        $campaign ??= new Campaign;
        $campaign->fill(self::columns($data))->save();

        return $campaign;
    }

    /** 今のインセンティブ率でポイントを計算し直す（率を変えたとき） */
    public function recalculateAll(): int
    {
        $count = 0;
        Campaign::query()->with('campaignCategory')->whereIn('provider', array_keys(self::providers()))->orderBy('id')
            ->each(function (Campaign $c) use (&$count) {
                $columns = self::columns(self::dataOf($c));
                $c->forceFill(['max_points' => $columns['max_points'], 'conversion_actions' => $columns['conversion_actions']])->save();
                $count++;
            });

        return $count;
    }

    /** 保存されている案件を、validate() の戻り値と同じ形にする（編集画面の初期値・書き出し・再計算用） */
    public static function dataOf(Campaign $c): array
    {
        $reward = $c->revenue_type === 'fixed_rate' ? $c->reward_rate : $c->reward_amount;

        return [
            'provider' => $c->provider,
            'external_id' => $c->external_id,
            'click_url' => $c->click_url,
            'name' => $c->name,
            'description' => $c->description,
            'conversion_condition' => $c->conversion_condition,
            'category' => $c->campaignCategory?->name,
            'platform' => $c->platform,
            'icon_url' => $c->icon_url,
            'revenue_type' => $c->revenue_type ?? 'fixed_amount',
            'reward' => $reward !== null ? self::trimDecimal((string) $reward) : '',
            'incentive_rate' => $c->incentive_rate !== null ? self::trimDecimal((string) $c->incentive_rate) : null,
            'auto_reward' => $c->auto_reward,
            'external_status' => $c->external_status === 'started' ? 'started' : 'paused',
            'starts_at' => $c->starts_at?->format('Y-m-d H:i'),
            'ends_at' => $c->ends_at?->format('Y-m-d H:i'),
        ];
    }

    public static function trimDecimal(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && trim($value) !== '' ? CarbonImmutable::parse($value, config('app.timezone')) : null;
    }

    /** 同じトランザクションで複数件を保存する（CSV の反映） */
    public function saveMany(array $items): void
    {
        DB::transaction(function () use ($items) {
            foreach ($items as $item) {
                $campaign = $item['campaign_id'] ? Campaign::query()->lockForUpdate()->findOrFail($item['campaign_id']) : null;
                $this->save($campaign, $item['data']);
            }
        });
    }
}
