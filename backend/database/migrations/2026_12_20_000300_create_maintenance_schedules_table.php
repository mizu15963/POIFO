<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // メンテナンスの予定（docs/specs/functional-spec.md 9.5、2026-12-20）。管理画面 A25 で登録する。
        // 登録するとサイトの上部に予定を出し、campaigns_stop_at を過ぎたら案件への遷移を止める。
        // メンテナンス自体の開始・終了は、GitHub Variables の MAINTENANCE_MODE と更新ワークフローで行う（ここでは切り替わらない）
        Schema::create('maintenance_schedules', function (Blueprint $table) {
            $table->id();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->dateTime('campaigns_stop_at');
            $table->timestamps();
            $table->index('ends_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_schedules');
    }
};
