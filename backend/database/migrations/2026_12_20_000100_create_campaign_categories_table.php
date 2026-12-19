<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * カテゴリをポイフォの表に分け、案件と外部キーでつなぐ（機能仕様 4.7、2026-12-20）。
 * 案件一覧 API から取り込む ASP のカテゴリ名は、ASP ごとの対応表でポイフォのカテゴリにつなぐ。
 *
 * 移し替え: 前の campaign_category_settings の行と、案件にあるカテゴリ名をそのままカテゴリにし、
 * 案件の category_id を名前で埋める。GF Rewards の案件にある名前は、同じ名前のカテゴリへの対応として対応表に入れる。
 * campaign_category_settings と campaigns.category は消さない（デプロイ中は古いコードが動くため。settings は次のリリースで消す）。
 */
return new class extends Migration
{
    /** 案件一覧 API から取り込む ASP（今は GF Rewards だけ） */
    private const API_PROVIDERS = ['gf_rewards'];

    public function up(): void
    {
        Schema::create('campaign_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 64)->unique();
            $table->string('label', 32)->nullable();
            $table->integer('sort_order')->nullable();
            $table->boolean('in_menu')->default(true);
            $table->timestamps();
        });

        Schema::create('campaign_category_mappings', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 32);
            $table->string('external_name', 64);
            $table->foreignId('campaign_category_id')->nullable()->constrained('campaign_categories')->nullOnDelete();
            $table->timestamps();
            $table->unique(['provider', 'external_name']);
        });

        Schema::table('campaigns', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->after('conversion_condition')->constrained('campaign_categories')->restrictOnDelete();
        });

        $now = now();
        foreach (DB::table('campaign_category_settings')->orderBy('id')->get() as $s) {
            DB::table('campaign_categories')->insert([
                'name' => $s->category, 'label' => $s->label, 'sort_order' => $s->sort_order, 'in_menu' => (bool) $s->in_menu,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $names = DB::table('campaigns')->whereNotNull('category')->where('category', '!=', '')->distinct()->orderBy('category')->pluck('category');
        foreach ($names as $name) {
            if (! DB::table('campaign_categories')->where('name', $name)->exists()) {
                DB::table('campaign_categories')->insert(['name' => $name, 'in_menu' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        $ids = DB::table('campaign_categories')->pluck('id', 'name');
        foreach ($names as $name) {
            DB::table('campaigns')->where('category', $name)->update(['category_id' => $ids[$name]]);
        }

        $pairs = DB::table('campaigns')->whereIn('provider', self::API_PROVIDERS)
            ->whereNotNull('category')->where('category', '!=', '')
            ->select('provider', 'category')->distinct()->get();
        foreach ($pairs as $p) {
            DB::table('campaign_category_mappings')->insert([
                'provider' => $p->provider, 'external_name' => $p->category, 'campaign_category_id' => $ids[$p->category],
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
        });
        Schema::dropIfExists('campaign_category_mappings');
        Schema::dropIfExists('campaign_categories');
    }
};
