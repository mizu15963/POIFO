<?php

namespace App\Services\Kpi;

use App\Http\Controllers\Auth\DebugLoginController;
use App\Models\Conversion;
use App\Models\EventParticipant;
use App\Models\PointTransaction;
use App\Models\User;
use App\Models\WithdrawalRequest;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * 管理画面 A19「KPI」の集計（docs/specs/functional-spec.md 9.3）。
 *
 * すべて DB にある記録から数える。日付は日本時間（APP_TIMEZONE）で区切る。
 * デバッグ用の会員（line_user_id が「debug:」で始まる）は数えない。
 * 日別は DATE(列) でまとめて1指標1クエリ、月別は月ごとに範囲で数える（人数のように日別を足せない指標があるため）。
 */
class KpiReport
{
    /** 表の列: キー => 見出し（日別・月別・CSV で同じ並び） */
    public const COLUMNS = [
        'signups' => '新規登録',
        'referred_signups' => 'うち紹介経由',
        'active_users' => '利用者数',
        'clicks' => '案件クリック',
        'clickers' => 'クリックした人数',
        'conversions' => '成果（発生）',
        'approved' => '成果（承認）',
        'rejected' => '成果（否認）',
        'revenue' => '報酬額（承認・円）',
        'points_earned' => '付与ポイント（自然付与）',
        'points_admin' => '付与ポイント（管理画面）',
        'gross_profit' => '粗利の目安（円）',
        'withdrawals' => '換金申請',
        'withdrawal_yen' => '換金申請額（円）',
        'event_attended' => 'イベント参加',
    ];

    /** 自然付与に数える台帳の種類 */
    public const EARNED_TYPES = [
        PointTransaction::TYPE_CONVERSION,
        PointTransaction::TYPE_REFERRAL,
        PointTransaction::TYPE_REFERRAL_INITIAL,
        PointTransaction::TYPE_EVENT_REWARD,
        PointTransaction::TYPE_OWN_CAMPAIGN,
    ];

    /** 人数（日別を足しても月の値にならないもの）。月の合計行は出さず、月別の表で数える */
    public const DISTINCT_COLUMNS = ['active_users', 'clickers'];

    /**
     * 1か月の日別。キーは Y-m-d、値は COLUMNS のキーごとの数。
     *
     * @return array<string, array<string, int>>
     */
    public function daily(CarbonImmutable $month): array
    {
        $start = $month->startOfMonth();
        $end = $start->addMonth();

        $rows = [];
        for ($d = $start; $d < $end; $d = $d->addDay()) {
            $rows[$d->toDateString()] = array_fill_keys(array_keys(self::COLUMNS), 0);
        }

        foreach ($this->definitions() as $key => [$query, $column, $aggregate]) {
            $result = $query($start, $end)
                ->selectRaw("DATE({$column}) as d, {$aggregate} as v")
                ->groupByRaw("DATE({$column})")
                ->pluck('v', 'd');
            foreach ($result as $date => $value) {
                $date = substr((string) $date, 0, 10);
                if (isset($rows[$date])) {
                    $rows[$date][$key] = $this->toInt($value);
                }
            }
        }

        foreach ($rows as &$row) {
            $row['gross_profit'] = $row['revenue'] - $row['points_earned'] - $row['points_admin'];
        }

        return $rows;
    }

    /**
     * 月ごとの合計。$months か月分、新しい月から並べる。キーは Y-m。
     * 日別の列に加えて、月末の会員数（members_end）と、その月に登録した人のうち
     * 案件をクリックした人数（cohort_clicked）・成果が出た人数（cohort_converted）を返す。
     *
     * @return array<string, array<string, int>>
     */
    public function monthly(CarbonImmutable $latest, int $months = 12): array
    {
        $rows = [];
        for ($i = 0; $i < $months; $i++) {
            $start = $latest->startOfMonth()->subMonths($i);
            $end = $start->addMonth();
            $row = [];
            foreach ($this->definitions() as $key => [$query, , $aggregate]) {
                $row[$key] = $this->toInt($query($start, $end)->selectRaw("{$aggregate} as v")->value('v'));
            }
            $row['gross_profit'] = $row['revenue'] - $row['points_earned'] - $row['points_admin'];
            $row['members_end'] = $this->membersAt($end);
            $row += $this->cohort($start, $end);
            $rows[$start->format('Y-m')] = $row;
        }

        return $rows;
    }

    /**
     * 今の時点の数（ホームの上に出すもの）。
     *
     * @return array<string, int>
     */
    public function snapshot(): array
    {
        $members = $this->members()->where('status', User::STATUS_ACTIVE);
        $total = (clone $members)->count();

        return [
            'members' => $total,
            'email_verified' => (clone $members)->whereNotNull('email_verified_at')->count(),
            'points_available' => (int) $this->ledger()->where('pt.status', PointTransaction::STATUS_CONFIRMED)->sum('pt.points'),
            'points_pending' => (int) $this->ledger()->where('pt.status', PointTransaction::STATUS_PENDING)->sum('pt.points'),
        ];
    }

    /**
     * 指標ごとの [範囲で絞ったクエリ, 日付の列, 集計式]。
     *
     * @return array<string, array{0: callable(CarbonImmutable, CarbonImmutable): Builder, 1: string, 2: string}>
     */
    private function definitions(): array
    {
        $between = fn (Builder $q, string $col, CarbonImmutable $s, CarbonImmutable $e) => $q->where($col, '>=', $s)->where($col, '<', $e);

        return [
            'signups' => [fn ($s, $e) => $between($this->members(), 'u.created_at', $s, $e), 'u.created_at', 'COUNT(*)'],
            'referred_signups' => [fn ($s, $e) => $between($this->members()->whereNotNull('u.referred_by_user_id'), 'u.created_at', $s, $e), 'u.created_at', 'COUNT(*)'],
            'active_users' => [fn ($s, $e) => $this->joinMembers(DB::table('user_active_days as x'))
                ->where('x.active_on', '>=', $s->toDateString())->where('x.active_on', '<', $e->toDateString()),
                'x.active_on', 'COUNT(DISTINCT x.user_id)'],
            'clicks' => [fn ($s, $e) => $between($this->joinMembers(DB::table('campaign_clicks as x')), 'x.created_at', $s, $e), 'x.created_at', 'COUNT(*)'],
            'clickers' => [fn ($s, $e) => $between($this->joinMembers(DB::table('campaign_clicks as x')), 'x.created_at', $s, $e), 'x.created_at', 'COUNT(DISTINCT x.user_id)'],
            'conversions' => [fn ($s, $e) => $between($this->conversions(), 'x.created_at', $s, $e), 'x.created_at', 'COUNT(*)'],
            'approved' => [fn ($s, $e) => $between($this->conversions()->where('x.status', Conversion::STATUS_APPROVED), 'x.authenticated_at', $s, $e), 'x.authenticated_at', 'COUNT(*)'],
            'rejected' => [fn ($s, $e) => $between($this->conversions()->where('x.status', Conversion::STATUS_REJECTED), 'x.authenticated_at', $s, $e), 'x.authenticated_at', 'COUNT(*)'],
            'revenue' => [fn ($s, $e) => $between($this->conversions()->where('x.status', Conversion::STATUS_APPROVED), 'x.authenticated_at', $s, $e), 'x.authenticated_at', 'COALESCE(SUM(x.net_cost), 0)'],
            // 会員に付けた確定ポイントを2つに分ける（1P=1円なので、両方を報酬額から引いて粗利の目安にする）。
            // 自然付与: 成果・紹介・イベント参加（イベントは管理画面で参加済みにして付くが、決まった参加ポイントなので自然付与に入れる）
            'points_earned' => [fn ($s, $e) => $between($this->ledger()->where('pt.status', PointTransaction::STATUS_CONFIRMED)
                ->whereIn('pt.type', self::EARNED_TYPES), 'pt.confirmed_at', $s, $e),
                'pt.confirmed_at', 'COALESCE(SUM(pt.points), 0)'],
            // 管理画面からの付与: 運営によるポイント調整のプラス分（マイナスの調整は含めない）
            'points_admin' => [fn ($s, $e) => $between($this->ledger()->where('pt.status', PointTransaction::STATUS_CONFIRMED)
                ->where('pt.type', PointTransaction::TYPE_ADJUSTMENT)->where('pt.points', '>', 0), 'pt.confirmed_at', $s, $e),
                'pt.confirmed_at', 'COALESCE(SUM(pt.points), 0)'],
            'withdrawals' => [fn ($s, $e) => $between($this->withdrawals(), 'x.created_at', $s, $e), 'x.created_at', 'COUNT(*)'],
            'withdrawal_yen' => [fn ($s, $e) => $between($this->withdrawals(), 'x.created_at', $s, $e), 'x.created_at', 'COALESCE(SUM(x.amount_yen), 0)'],
            'event_attended' => [fn ($s, $e) => $between($this->joinMembers(DB::table('event_participants as x'))
                ->join('events as ev', 'ev.id', '=', 'x.event_id')
                ->where('x.status', EventParticipant::STATUS_ATTENDED), 'ev.starts_at', $s, $e),
                'ev.starts_at', 'COUNT(*)'],
        ];
    }

    /** 報酬額（DECIMAL）は円未満を四捨五入して整数にそろえる（金額は整数で扱う） */
    private function toInt(mixed $value): int
    {
        return (int) round((float) ($value ?? 0));
    }

    /** デバッグ用を除いた会員 */
    private function members(): Builder
    {
        return DB::table('users as u')->where('u.line_user_id', 'not like', DebugLoginController::LINE_USER_ID_PREFIX.'%');
    }

    private function joinMembers(Builder $q): Builder
    {
        return $q->join('users as u', 'u.id', '=', 'x.user_id')
            ->where('u.line_user_id', 'not like', DebugLoginController::LINE_USER_ID_PREFIX.'%');
    }

    /** 成果（会員が分からず保留中のものも数える。会員がいればデバッグ用は除く） */
    private function conversions(): Builder
    {
        return DB::table('conversions as x')
            ->leftJoin('users as u', 'u.id', '=', 'x.user_id')
            ->where(fn ($q) => $q->whereNull('u.id')
                ->orWhere('u.line_user_id', 'not like', DebugLoginController::LINE_USER_ID_PREFIX.'%'));
    }

    private function ledger(): Builder
    {
        return DB::table('point_transactions as pt')->join('users as u', 'u.id', '=', 'pt.user_id')
            ->where('u.line_user_id', 'not like', DebugLoginController::LINE_USER_ID_PREFIX.'%');
    }

    /** 換金申請（却下したものは除く） */
    private function withdrawals(): Builder
    {
        return $this->joinMembers(DB::table('withdrawal_requests as x'))->where('x.status', '<>', WithdrawalRequest::STATUS_REJECTED);
    }

    /** その時点で登録していて、退会していなかった会員の数（停止中は含める） */
    private function membersAt(CarbonImmutable $at): int
    {
        return $this->members()->where('u.created_at', '<', $at)
            ->where(fn ($q) => $q->whereNull('u.withdrawn_at')->orWhere('u.withdrawn_at', '>=', $at))
            ->count();
    }

    /**
     * その月に登録した人のうち、案件をクリックした人数・成果が出た人数（今日までに。承認・判定中。否認は除く）。
     *
     * @return array{cohort_clicked: int, cohort_converted: int}
     */
    private function cohort(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $signedUp = fn () => $this->members()->where('u.created_at', '>=', $start)->where('u.created_at', '<', $end);

        return [
            'cohort_clicked' => $signedUp()->whereExists(fn ($q) => $q->from('campaign_clicks as c')->whereColumn('c.user_id', 'u.id'))->count(),
            'cohort_converted' => $signedUp()->whereExists(fn ($q) => $q->from('conversions as c')->whereColumn('c.user_id', 'u.id')
                ->where('c.status', '<>', Conversion::STATUS_REJECTED))->count(),
        ];
    }
}
