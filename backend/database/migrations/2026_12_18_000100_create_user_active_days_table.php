<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // KPI 用に、会員がサイトを使った日を1日1行で残す（docs/specs/functional-spec.md 9.3、2026-12-18）。
        // ログインは Cookie で長く続くので last_login_at だけでは「その日に使った人数」が出せない。
        // ログイン中の API 呼び出しがあった日を記録し、日・月ごとの利用者数（DAU・MAU）を数える
        Schema::create('user_active_days', function (Blueprint $table) {
            $table->date('active_on');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['active_on', 'user_id']);
            $table->index('user_id');
        });

        // 同じ日に何度も書き込まないための目印（日付が変わって最初の API 呼び出しでだけ上の表に足す）
        Schema::table('users', function (Blueprint $table) {
            $table->date('last_active_on')->nullable()->after('last_login_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('last_active_on');
        });
        Schema::dropIfExists('user_active_days');
    }
};
