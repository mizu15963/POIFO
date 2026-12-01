<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 利用規約（2026-12-01 受領）に合わせた会員の列。
 * - 規約への同意（機能仕様 3.5）: 同意した日時と版
 * - ポイントの有効期限（機能仕様 5.3）: 最後に確定ポイントを獲得した日時（＋180日で失効）
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('terms_agreed_at')->nullable()->after('email_marketing_opt_in');
            $table->string('terms_version', 16)->nullable()->after('terms_agreed_at');
            $table->timestamp('last_point_earned_at')->nullable()->after('terms_version');
            // 毎日の失効処理で期限切れの会員を探す
            $table->index('last_point_earned_at');
        });

        // いまある台帳から入れておく（期限が延びる種類の、確定したプラスの行の最新）
        $latest = DB::table('point_transactions')
            ->select('user_id', DB::raw('MAX(COALESCE(confirmed_at, created_at)) as earned_at'))
            ->where('status', 'confirmed')
            ->where('points', '>', 0)
            ->whereIn('type', ['conversion', 'event_reward', 'referral', 'referral_initial', 'adjustment'])
            ->groupBy('user_id')
            ->get();

        foreach ($latest as $row) {
            DB::table('users')->where('id', $row->user_id)->update(['last_point_earned_at' => $row->earned_at]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['last_point_earned_at']);
            $table->dropColumn(['terms_agreed_at', 'terms_version', 'last_point_earned_at']);
        });
    }
};
