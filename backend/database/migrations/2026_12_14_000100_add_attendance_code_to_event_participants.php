<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 参加認証コードと開始時・終了時の参加確認（docs/specs/functional-spec.md 8.2、2026-12-14）。
        // ミーティングにはニックネームで入ってよいので、チャットに送ってもらうコードで会員と紐付ける
        Schema::table('event_participants', function (Blueprint $table) {
            $table->char('attendance_code', 6)->nullable()->after('status');
            $table->timestamp('start_checked_at')->nullable()->after('cancelled_at');
            $table->timestamp('end_checked_at')->nullable()->after('start_checked_at');
        });

        // 登録済みの参加にもコードを振る（イベントの中で重ならないように）
        $used = [];
        foreach (DB::table('event_participants')->orderBy('id')->get(['id', 'event_id']) as $row) {
            do {
                $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            } while (isset($used[$row->event_id][$code]));
            $used[$row->event_id][$code] = true;
            DB::table('event_participants')->where('id', $row->id)->update(['attendance_code' => $code]);
        }

        Schema::table('event_participants', function (Blueprint $table) {
            $table->char('attendance_code', 6)->nullable(false)->change();
            $table->unique(['event_id', 'attendance_code']);
        });
    }

    public function down(): void
    {
        Schema::table('event_participants', function (Blueprint $table) {
            $table->dropUnique(['event_id', 'attendance_code']);
            $table->dropColumn(['attendance_code', 'start_checked_at', 'end_checked_at']);
        });
    }
};
