<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// エラー時の補填（2026-12-17）。
// - postback_logs: 「処理失敗」を管理画面から再処理した記録（どの管理者が・いつ・結果はどのログか）
// - conversions: 確定（承認・否認）した後に、違う状態の通知が届いた記録（台帳は変えず、管理者が確認する）
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('postback_logs', function (Blueprint $table) {
            $table->timestamp('reprocessed_at')->nullable();
            $table->foreignId('reprocessed_by_admin_id')->nullable()->constrained('admins');
            $table->foreignId('reprocess_log_id')->nullable()->constrained('postback_logs');
            $table->index(['result', 'reprocessed_at']);
        });

        Schema::table('conversions', function (Blueprint $table) {
            $table->string('conflict_status', 16)->nullable()->index(); // 確定後に届いた通知の状態（approved / rejected）
            $table->timestamp('conflict_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversions', function (Blueprint $table) {
            $table->dropIndex(['conflict_status']);
            $table->dropColumn(['conflict_status', 'conflict_at']);
        });

        Schema::table('postback_logs', function (Blueprint $table) {
            $table->dropIndex(['result', 'reprocessed_at']);
            $table->dropConstrainedForeignId('reprocess_log_id');
            $table->dropConstrainedForeignId('reprocessed_by_admin_id');
            $table->dropColumn('reprocessed_at');
        });
    }
};
