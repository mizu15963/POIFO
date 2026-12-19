<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 会員への率を案件ごとに変えられるようにする（機能仕様 5.4、2026-12-20 yamada）。NULL なら ASP 共通の率（config poifo.providers）
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->decimal('incentive_rate', 5, 2)->nullable()->after('reward_rate');
        });
    }

    public function down(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn('incentive_rate');
        });
    }
};
