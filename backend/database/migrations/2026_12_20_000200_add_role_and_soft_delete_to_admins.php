<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 管理ユーザの権限（owner = 管理者 / staff = スタッフ）と削除（記録を残す論理削除）。機能仕様 9.4
        Schema::table('admins', function (Blueprint $table) {
            $table->string('role', 16)->default('staff')->after('password');
            $table->softDeletes();
        });

        // それまでの管理ユーザは全部の操作ができたので、管理者にする
        DB::table('admins')->update(['role' => 'owner']);
    }

    public function down(): void
    {
        Schema::table('admins', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropColumn('role');
        });
    }
};
