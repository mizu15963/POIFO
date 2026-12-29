<?php

namespace App\Services\Campaigns;

use App\Models\Campaign;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 案件の CSV の取り込み・書き出し（機能仕様 4.9）。AD.TRACK・自社の案件だけ。
 *
 * - 文字コードは UTF-8（Excel で保存した BOM 付きも読む）。1行目は見出し（列の順は問わない）
 * - ポイフォ案件ID があればその案件を更新、空なら「ASP＋広告ID」で探して更新か新規
 * - エラーが1行でもあれば反映しない（preview → 確認 → apply）
 */
class CampaignCsv
{
    /** 見出し → 入力のキー（書き出しもこの順） */
    public const COLUMNS = [
        'ポイフォ案件ID' => 'id',
        'ASP' => 'provider',
        '広告ID' => 'external_id',
        '計測リンク' => 'click_url',
        '案件名' => 'name',
        '説明' => 'description',
        '成果条件' => 'conversion_condition',
        'カテゴリ' => 'category',
        '対象端末' => 'platform',
        'アイコンURL' => 'icon_url',
        '報酬の種類' => 'revenue_type',
        '報酬額' => 'reward',
        'インセンティブ率' => 'incentive_rate',
        '掲載状態' => 'external_status',
        '掲載開始' => 'starts_at',
        '掲載終了' => 'ends_at',
        '自動付与' => 'auto_reward',
    ];

    /** なくてもよい列（インセンティブ率は 2026-12-20、自動付与は 2026-12-29 に足したので、前の形の CSV も読めるように） */
    public const OPTIONAL_COLUMNS = ['ポイフォ案件ID', 'インセンティブ率', '自動付与'];

    /** 前の見出し → 今の見出し（「会員への率」は 2026-12-20 に「インセンティブ率」へ改名。書き出し済みの CSV も読めるように） */
    public const HEADER_ALIASES = ['会員への率' => 'インセンティブ率'];

    /** 1回に取り込める行数 */
    public const MAX_ROWS = 1000;

    public function __construct(private ManualCampaigns $campaigns) {}

    /**
     * CSV を読んで、行ごとに「新規・更新・エラー」を決める。DB は変えない。
     *
     * @return array{rows: list<array{line: int, action: ?string, campaign_id: ?int, name: string, data: array<string, mixed>, errors: list<string>}>, errors: list<string>, counts: array{create: int, update: int, error: int}}
     */
    public function preview(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? '';
        if (! mb_check_encoding($content, 'UTF-8')) {
            return self::fileError('文字コードが UTF-8 ではありません。Excel では「CSV UTF-8（コンマ区切り）」で保存してください。');
        }

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $header = fgetcsv($handle, escape: '');
        if (! is_array($header) || $header === [null]) {
            return self::fileError('1行目に見出しがありません。');
        }
        $header = array_map(fn ($h) => self::HEADER_ALIASES[trim((string) $h)] ?? trim((string) $h), $header);
        $unknown = array_diff($header, array_keys(self::COLUMNS));
        $missing = array_diff(array_diff(array_keys(self::COLUMNS), self::OPTIONAL_COLUMNS), $header);
        if ($unknown !== [] || $missing !== []) {
            return self::fileError(trim(
                ($missing ? '見出しが足りません: '.implode('・', $missing).'。' : '').
                ($unknown ? '知らない見出しがあります: '.implode('・', $unknown).'。' : '')
            ));
        }

        $rows = [];
        $seen = [];
        $line = 1;
        while (($cells = fgetcsv($handle, escape: '')) !== false) {
            $line++;
            if ($cells === [null] || implode('', array_map('trim', array_map('strval', $cells))) === '') {
                continue; // 空行は飛ばす
            }
            if (count($rows) >= self::MAX_ROWS) {
                fclose($handle);

                return self::fileError('1回に取り込めるのは '.self::MAX_ROWS.' 行までです。分けて取り込んでください。');
            }

            $input = [];
            foreach ($header as $i => $title) {
                $input[self::COLUMNS[$title]] = trim((string) ($cells[$i] ?? ''));
            }
            $rows[] = $this->previewRow($line, $input, $seen);
        }
        fclose($handle);

        if ($rows === []) {
            return self::fileError('取り込む行がありません。');
        }

        $counts = ['create' => 0, 'update' => 0, 'error' => 0];
        foreach ($rows as $row) {
            $counts[$row['errors'] ? 'error' : $row['action']]++;
        }

        return ['rows' => $rows, 'errors' => [], 'counts' => $counts];
    }

    /**
     * preview の結果を反映する（エラーがあれば何もしない）。
     *
     * @return array{create: int, update: int}
     *
     * @throws \RuntimeException エラーのある行があるとき
     */
    public function apply(array $preview): array
    {
        if ($preview['errors'] !== [] || ($preview['counts']['error'] ?? 1) > 0) {
            throw new \RuntimeException('エラーのある行があるため反映できません。');
        }

        $this->campaigns->saveMany(array_map(fn ($r) => ['campaign_id' => $r['campaign_id'], 'data' => $r['data']], $preview['rows']));

        return ['create' => $preview['counts']['create'], 'update' => $preview['counts']['update']];
    }

    /** 管理画面で登録した案件（AD.TRACK・自社）を、取り込みと同じ形の CSV で書き出す */
    public function export(): StreamedResponse
    {
        $filename = 'campaigns-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // Excel で文字化けしないように
            fputcsv($out, array_keys(self::COLUMNS), escape: '');
            Campaign::query()->with('campaignCategory')->whereIn('provider', array_keys(ManualCampaigns::providers()))->orderBy('id')
                ->each(function (Campaign $c) use ($out) {
                    $d = ManualCampaigns::dataOf($c);
                    fputcsv($out, [
                        $c->id,
                        $d['provider'],
                        $d['external_id'],
                        $d['click_url'],
                        $d['name'],
                        $d['description'],
                        $d['conversion_condition'],
                        $d['category'],
                        $d['platform'],
                        $d['icon_url'],
                        ManualCampaigns::REVENUE_TYPES[$d['revenue_type']] ?? $d['revenue_type'],
                        $d['reward'],
                        $d['incentive_rate'],
                        ManualCampaigns::STATUSES[$d['external_status']],
                        $d['starts_at'],
                        $d['ends_at'],
                        OwnCampaignRewards::TRIGGERS[$d['auto_reward'] ?? ''] ?? null,
                    ], escape: '');
                });
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @param  array<string, true>  $seen  ファイルの中で同じ案件が2回出てこないか */
    private function previewRow(int $line, array $input, array &$seen): array
    {
        $errors = [];
        $input['provider'] = self::providerCode($input['provider']);
        $input['revenue_type'] = array_search($input['revenue_type'], ManualCampaigns::REVENUE_TYPES, true) ?: $input['revenue_type'];
        $input['external_status'] = array_search($input['external_status'], ManualCampaigns::STATUSES, true) ?: $input['external_status'];
        if (array_key_exists('auto_reward', $input)) {
            $input['auto_reward'] = array_search($input['auto_reward'], OwnCampaignRewards::TRIGGERS, true) ?: $input['auto_reward'];
        }
        $input['platform'] = $input['platform'] !== '' ? strtolower($input['platform']) : null;
        foreach (['description', 'conversion_condition', 'icon_url', 'starts_at', 'ends_at', 'external_id', 'incentive_rate', 'auto_reward'] as $optional) {
            if (array_key_exists($optional, $input) && $input[$optional] === '') {
                $input[$optional] = null;
            }
        }

        $campaign = null;
        $id = $input['id'] ?? '';
        unset($input['id']);
        if ($id !== '') {
            $campaign = ctype_digit($id) ? Campaign::find((int) $id) : null;
            if (! $campaign) {
                $errors[] = "ポイフォ案件ID {$id} の案件がありません。";
            } elseif (! ManualCampaigns::isManual($campaign->provider)) {
                $errors[] = "ポイフォ案件ID {$id} は管理画面では編集できない案件です（".ManualCampaigns::providerName($campaign->provider).'）。';
                $campaign = null;
            } elseif ($campaign->provider !== $input['provider']) {
                $errors[] = 'ASP は変えられません（今は '.ManualCampaigns::providerName($campaign->provider).'）。';
            }
        } elseif ($input['provider'] !== '' && $input['external_id'] !== null) {
            $campaign = Campaign::query()->where('provider', $input['provider'])->where('external_id', $input['external_id'])->first();
        }

        // インセンティブ率の列がない（前の形の）CSV では、今の案件の率を変えない
        if (! array_key_exists('incentive_rate', $input)) {
            $input['incentive_rate'] = $campaign ? ManualCampaigns::dataOf($campaign)['incentive_rate'] : null;
        }

        // 自動付与の列がない CSV でも同じ（知らないうちに付与が止まらないように）
        if (! array_key_exists('auto_reward', $input)) {
            $input['auto_reward'] = $campaign?->auto_reward;
        }

        [$data, $validationErrors] = ManualCampaigns::validate($input, $campaign);
        $errors = array_merge($errors, $validationErrors);

        $key = $campaign ? 'id:'.$campaign->id : ($input['external_id'] !== null ? 'ext:'.$input['provider'].':'.$input['external_id'] : null);
        if ($key !== null) {
            if (isset($seen[$key])) {
                $errors[] = "同じ案件が {$seen[$key]} 行目にもあります。";
            } else {
                $seen[$key] = $line;
            }
        }

        return [
            'line' => $line,
            'action' => $campaign ? 'update' : 'create',
            'campaign_id' => $campaign?->id,
            'name' => (string) ($input['name'] ?? ''),
            'data' => $data,
            'errors' => array_values(array_unique($errors)),
        ];
    }

    /** ASP の列はコード（adtrack・own）か名前（AD.TRACK・自社）で書ける */
    private static function providerCode(string $value): string
    {
        foreach (ManualCampaigns::providers() as $code => $p) {
            if (strcasecmp($value, $code) === 0 || $value === $p['name']) {
                return $code;
            }
        }

        return $value;
    }

    private static function fileError(string $message): array
    {
        return ['rows' => [], 'errors' => [$message], 'counts' => ['create' => 0, 'update' => 0, 'error' => 0]];
    }
}
