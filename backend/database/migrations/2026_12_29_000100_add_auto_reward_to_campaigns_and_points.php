<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// サイト内で達成が分かる自社案件（機能仕様 4.10）。ASP の成果通知を待たずに、達成したらポイントを付ける。
// - campaigns.auto_reward: 何を達成したら付けるか（email_verification = メールアドレスの確認）。空ならふつうの案件
// - point_transactions.reward_key: 同じ達成で二度付けないための一意キー（「種類:会員の id」）
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->string('auto_reward', 32)->nullable()->after('incentive_rate');
        });
        Schema::table('point_transactions', function (Blueprint $table) {
            $table->string('reward_key', 64)->nullable()->unique()->after('event_participant_id');
        });
    }

    public function down(): void
    {
        Schema::table('point_transactions', function (Blueprint $table) {
            $table->dropUnique(['reward_key']);
            $table->dropColumn('reward_key');
        });
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn('auto_reward');
        });
    }
};
