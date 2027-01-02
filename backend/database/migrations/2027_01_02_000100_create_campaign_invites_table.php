<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 招待URL限定の案件（機能仕様 4.11）。
// - campaigns.is_invite_only: 1 なら一覧に出さず、招待URLを開いた人だけに見せる（運営の表示設定）
// - campaign_invites: 管理画面で発行した招待URL。1つの案件に何本でも発行し、1本ずつ止められる
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->boolean('is_invite_only')->default(false)->after('is_hidden');
        });
        Schema::create('campaign_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->string('token', 64)->unique();
            // 渡した相手などの控え（会員には見せない）
            $table->string('label', 100)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    /** 戻すと、招待URL限定にしていた案件は一覧に出るようになる（戻す前に非表示にすること） */
    public function down(): void
    {
        Schema::dropIfExists('campaign_invites');
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn('is_invite_only');
        });
    }
};
