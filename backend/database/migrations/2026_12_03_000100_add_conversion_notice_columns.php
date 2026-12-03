<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 会員への成果のお知らせメール（機能仕様 6.4）。
 * - users.email_conversion_notice: 受け取るか（取引の連絡なので既定はオン。お得情報のメールとは別）
 * - conversions.notified_status: 最後にお知らせを送った状態（同じ状態で二度送らない）
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('email_conversion_notice')->default(true)->after('email_marketing_opt_in');
        });

        Schema::table('conversions', function (Blueprint $table) {
            $table->string('notified_status', 16)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('conversions', function (Blueprint $table) {
            $table->dropColumn('notified_status');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('email_conversion_notice');
        });
    }
};
