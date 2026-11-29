<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // イベントの「担当」（任意の文字。詳細ページの本文の下に出す。空なら出さない。2026-11-29 yamada さん）
        Schema::table('events', function (Blueprint $table) {
            $table->string('staff_name', 50)->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('staff_name');
        });
    }
};
