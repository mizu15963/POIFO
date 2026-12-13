<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // イベントはオープンチャットをやめて Zoom・Google Meet のオンライン開催にする（2026-12-12 yamada さん）。
        // URL を参加者にだけ当日から見せる仕組みはそのままなので、列の名前だけ「参加URL」に変える（登録済みの値は引き継ぐ）
        Schema::table('events', function (Blueprint $table) {
            $table->renameColumn('openchat_url', 'join_url');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->renameColumn('join_url', 'openchat_url');
        });
    }
};
