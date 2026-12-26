<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 会員1人に宛てた個別のお知らせ（機能仕様 11.1.1）。
 * 全員向けの news に宛先の列を足すと、絞り込みを1か所忘れただけで他人に見えてしまうので、テーブルを分ける。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('kind', 32);
            $table->string('title');
            $table->text('body');
            $table->timestamp('read_at')->nullable();
            // 管理画面から手で送った人（自動のお知らせは空）
            $table->foreignId('created_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
            // 未読の数（/v1/me で毎回数える）
            $table->index(['user_id', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_notices');
    }
};
