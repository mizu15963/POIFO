<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * デジタルギフトで発行する交換先（機能仕様 7.7）。発行の結果を申請の行に持つ。
 * gift_request_id は先方の冪等キー（二重発行を防ぐ）。デポジット不足などで作り直すときは空に戻す。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('withdrawal_requests', function (Blueprint $table) {
            $table->string('gift_request_id', 40)->nullable()->unique()->after('paid_by');
            $table->text('gift_url')->nullable()->after('gift_request_id');
            $table->string('gift_resource_id', 64)->nullable()->after('gift_url');
            $table->timestamp('gift_expires_at')->nullable()->after('gift_resource_id');
            $table->unsignedInteger('gift_payment_total')->nullable()->after('gift_expires_at');
            $table->string('gift_error', 255)->nullable()->after('gift_payment_total');
            $table->timestamp('gift_error_at')->nullable()->after('gift_error');
        });
    }

    public function down(): void
    {
        Schema::table('withdrawal_requests', function (Blueprint $table) {
            $table->dropUnique(['gift_request_id']);
            $table->dropColumn(['gift_request_id', 'gift_url', 'gift_resource_id', 'gift_expires_at', 'gift_payment_total', 'gift_error', 'gift_error_at']);
        });
    }
};
