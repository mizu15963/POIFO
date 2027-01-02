<?php

namespace App\Services\Release;

use App\Models\AdminAuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * 公開前に、テストで入ったデータを消す（docs/server/README.md「公開前の DB リセット」）。
 * 「会員の行は消さない」の唯一の例外。公開後は使わない（設定 poifo.release_reset_enabled が true のときだけ動く）。
 */
class ReleaseReset
{
    /** 消すテーブル。外部キーで参照している側から先に並べる */
    public const DELETE = [
        'referral_rewards',
        'point_transactions',
        'withdrawal_requests',
        'conversions',
        'postback_logs',
        'event_participants',
        'events',
        'favorites',
        'campaign_clicks',
        'campaign_tags',
        'campaign_invites',
        'campaigns',
        'news',
        'member_notices',
        'email_verifications',
        'user_active_days',
        'users',
        'maintenance_schedules',
        'admin_audit_logs',
        'sessions',
        'jobs',
        'job_batches',
        'failed_jobs',
        'cache',
        'cache_locks',
    ];

    /** 残すテーブル（管理ユーザ・カテゴリ・友達紹介の設定） */
    public const KEEP = [
        'migrations',
        'admins',
        'campaign_categories',
        'campaign_category_mappings',
        'campaign_category_settings',
        'referral_ranks',
        'referral_settings',
        'password_reset_tokens',
    ];

    /**
     * どちらの一覧にもないテーブル。あとから足したテーブルの消し忘れを防ぐため、1つでもあれば実行しない。
     *
     * @return list<string>
     */
    public function unknownTables(): array
    {
        return array_values(array_diff($this->tables(), self::DELETE, self::KEEP));
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, int>
     */
    public function counts(array $tables): array
    {
        $counts = [];
        foreach (array_intersect($tables, $this->tables()) as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    /** @return array<string, int> 消した件数 */
    public function run(): array
    {
        if (! config('poifo.release_reset_enabled')) {
            throw new RuntimeException('Release reset is disabled.');
        }

        if ($unknown = $this->unknownTables()) {
            throw new RuntimeException('Unknown tables: '.implode(', ', $unknown));
        }

        // TRUNCATE は途中で失敗すると戻せないので使わない。DELETE なら1つのトランザクションにでき、ID の続きも保たれるので、
        // テスト中の案件・会員の ID を持った通知が後から届いても、新しい案件・会員に結び付かない
        return DB::transaction(function () {
            // 同じテーブルの中の参照は、先に外さないと消せない
            DB::table('users')->whereNotNull('referred_by_user_id')->update(['referred_by_user_id' => null]);
            DB::table('postback_logs')->whereNotNull('reprocess_log_id')->update(['reprocess_log_id' => null]);

            $deleted = [];
            foreach (array_intersect(self::DELETE, $this->tables()) as $table) {
                $deleted[$table] = DB::table($table)->delete();
            }

            AdminAuditLog::create(['action' => 'release.reset_by_cli', 'payload' => ['deleted' => $deleted]]);

            return $deleted;
        });
    }

    /** @return list<string> */
    private function tables(): array
    {
        return Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false);
    }
}
