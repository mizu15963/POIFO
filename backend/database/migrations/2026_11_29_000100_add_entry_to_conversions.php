<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 成果の入口（機能仕様 4.8、2026-11-29 決定）。入口ごとに GF Rewards のインセンティブ率が違うため、
 * 成果通知の media_session_1 から決めて記録する: list（案件一覧）／ ow（オファーウォール）
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversions', function (Blueprint $table) {
            $table->string('entry', 16)->default('list')->after('external_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('conversions', function (Blueprint $table) {
            $table->dropColumn('entry');
        });
    }
};
