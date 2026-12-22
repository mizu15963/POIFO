<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 口座登録と手作業の銀行振込をやめる（2026-12-22 yamada。交換はデジタルギフト®だけで、ポイフォは口座情報を取得・保管しない）。
 *
 * - bank_accounts（会員が登録した振込先口座）を消す
 * - 手作業の銀行振込（exchange_method = bank_transfer）の申請に残る口座の写し（recipient_snapshot）を空にする。
 *   申請そのもの（ポイント・金額・状態）は台帳とのつながりのため残す
 *
 * 元に戻せない（消した口座情報は戻らない）。down はテーブルの形だけ作り直す。
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('withdrawal_requests')->where('exchange_method', 'bank_transfer')->update(['recipient_snapshot' => null]);

        Schema::dropIfExists('bank_accounts');
    }

    public function down(): void
    {
        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained();
            $table->char('bank_code', 4);
            $table->string('bank_name')->nullable();
            $table->char('branch_code', 3);
            $table->string('branch_name')->nullable();
            $table->string('account_type', 16);
            $table->text('account_number');
            $table->string('account_holder_kana');
            $table->char('account_fingerprint', 64)->index();
            $table->string('holder_name_key')->index();
            $table->timestamps();
        });
    }
};
