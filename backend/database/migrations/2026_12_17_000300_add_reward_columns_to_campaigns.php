<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 管理画面（CSV・手入力）で登録する案件（AD.TRACK・自社。機能仕様 4.9・5.4）。
// - reward_amount / reward_rate: ポイフォが受け取る報酬（定額は円・税抜、定率は %）。会員に見せるポイントはこれに会員への率を掛けて計算する
// - external_id: 自社案件は広告ID がないので空でもよくする（一意は provider + external_id のまま。NULL 同士は重ならない）
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->decimal('reward_amount', 12, 2)->nullable()->after('max_points');
            $table->decimal('reward_rate', 5, 2)->nullable()->after('reward_amount');
            $table->string('external_id', 64)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn(['reward_amount', 'reward_rate']);
        });
        // 戻す前に、広告ID のない自社案件があれば消すか広告ID を入れておく（NOT NULL に戻せないため）
        Schema::table('campaigns', function (Blueprint $table) {
            $table->string('external_id', 64)->nullable(false)->change();
        });
    }
};
