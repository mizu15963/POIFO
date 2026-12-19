<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Models\Campaign;
use App\Models\CampaignCategory;
use App\Models\CampaignCategoryMapping;
use App\Services\GfRewards\CampaignClient;
use App\Services\GfRewards\CampaignSynchronizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// カテゴリ（docs/specs/functional-spec.md 4.7）: ポイフォのカテゴリ表・案件の外部キー・ASP のカテゴリの対応表
class CampaignCategoryTest extends TestCase
{
    use RefreshDatabase;

    private function category(string $name): CampaignCategory
    {
        return CampaignCategory::firstOrCreate(['name' => $name]);
    }

    private function campaign(string $id, ?string $category, array $attrs = []): Campaign
    {
        return Campaign::create($attrs + [
            'external_id' => $id, 'name' => "案件{$id}", 'click_url' => 'https://example.com/c', 'external_status' => 'started',
            'category_id' => $category !== null ? $this->category($category)->id : null,
        ]);
    }

    private function admin(): Admin
    {
        return Admin::factory()->create();
    }

    /** GF Rewards の案件連携 API の結果を差し替えて同期する */
    private function sync(array $items): void
    {
        $client = $this->createMock(CampaignClient::class);
        $client->method('fetchAll')->willReturn($items);
        (new CampaignSynchronizer($client))->sync();
    }

    private function gfItem(string $id, string $category): array
    {
        return ['campaign_id' => $id, 'click_url' => 'https://example.com/gf', 'name' => "GF{$id}", 'category' => $category, 'status' => 'started', 'conversion_actions' => []];
    }

    public function test_default_categories_come_from_the_old_settings(): void
    {
        $this->assertDatabaseHas('campaign_categories', ['name' => 'クレジットカード（申込・発券）', 'label' => 'カード発行', 'in_menu' => true]);
        $this->assertSame(9, CampaignCategory::count());
    }

    public function test_categories_are_counted_by_foreign_key_and_ordered_by_count(): void
    {
        $this->campaign('a1', 'アプリインストール');
        $this->campaign('a2', 'アプリインストール');
        $this->campaign('b1', '口座開設');
        $this->campaign('c1', '新しいカテゴリ');
        // 掲載していない案件・未分類の案件は数えない
        $this->campaign('x1', '資料請求', ['is_hidden' => true]);
        $this->campaign('n1', null, ['category' => '先方の名前']);

        $this->asApiHost()->getJson('/v1/campaign-categories')->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0', ['name' => 'アプリインストール', 'label' => 'アプリ', 'count' => 2, 'in_menu' => true])
            ->assertJsonPath('data.1.name', '口座開設')
            // 表示名がないカテゴリは名前のまま
            ->assertJsonPath('data.2', ['name' => '新しいカテゴリ', 'label' => '新しいカテゴリ', 'count' => 1, 'in_menu' => true]);
    }

    public function test_sort_order_and_in_menu_are_applied(): void
    {
        $this->campaign('a1', 'アプリインストール');
        $this->campaign('a2', 'アプリインストール');
        $this->campaign('b1', '口座開設');
        CampaignCategory::where('name', '口座開設')->update(['sort_order' => 1, 'label' => '口座']);
        CampaignCategory::where('name', 'アプリインストール')->update(['in_menu' => false]);

        $this->asApiHost()->getJson('/v1/campaign-categories')->assertOk()
            ->assertJsonPath('data.0', ['name' => '口座開設', 'label' => '口座', 'count' => 1, 'in_menu' => true])
            ->assertJsonPath('data.1.in_menu', false);
    }

    public function test_campaign_list_filters_by_category_name_and_returns_poifo_name(): void
    {
        $this->campaign('a1', 'アプリインストール', ['category' => 'GFの名前']);
        $this->campaign('b1', '口座開設');
        $this->campaign('n1', null);

        $this->asApiHost()->getJson('/v1/campaigns?category='.urlencode('アプリインストール'))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.category', 'アプリインストール');
        $this->asApiHost()->getJson('/v1/campaigns?category='.urlencode('ないカテゴリ'))->assertOk()->assertJsonCount(0, 'data');
        // 未分類の案件も「すべて」には出る（category は null）
        $this->asApiHost()->getJson('/v1/campaigns')->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.category', null);
    }

    public function test_sync_uses_the_mapping_and_registers_unknown_names_as_unmapped(): void
    {
        CampaignCategoryMapping::create(['provider' => 'gf_rewards', 'external_name' => 'アプリDL', 'campaign_category_id' => $this->category('アプリインストール')->id]);

        $this->sync([$this->gfItem('1', 'アプリDL'), $this->gfItem('2', '初めて見る名前'), $this->gfItem('3', '初めて見る名前')]);

        $this->assertDatabaseHas('campaigns', ['external_id' => '1', 'category' => 'アプリDL', 'category_id' => $this->category('アプリインストール')->id]);
        $this->assertDatabaseHas('campaigns', ['external_id' => '2', 'category' => '初めて見る名前', 'category_id' => null]);
        $this->assertSame(1, CampaignCategoryMapping::where('external_name', '初めて見る名前')->whereNull('campaign_category_id')->count());

        // 管理画面に未対応の件数が出る
        $this->asAdminHost()->actingAs($this->admin(), 'admin')->get('/campaign-categories')->assertOk()
            ->assertSee('対応先が決まっていない ASP のカテゴリが 1 件あります')->assertSee('初めて見る名前');
    }

    public function test_changing_a_mapping_reassigns_campaigns_immediately_and_sync_follows_it(): void
    {
        $this->sync([$this->gfItem('1', '先方の名前'), $this->gfItem('2', '先方の名前')]);
        $mapping = CampaignCategoryMapping::where('external_name', '先方の名前')->sole();
        $target = $this->category('口座開設');
        // 手入力の案件は対応表の影響を受けない
        $own = $this->campaign('own-1', '資料請求', ['provider' => 'own', 'category' => '先方の名前']);

        $this->asAdminHost()->actingAs($this->admin(), 'admin')->put('/campaign-categories/mappings', ['mappings' => [
            ['id' => $mapping->id, 'campaign_category_id' => (string) $target->id],
        ]])->assertRedirect('/campaign-categories')->assertSessionHas('status', '対応表を保存しました（案件 2 件のカテゴリを付け直しました）。');

        $this->assertSame(2, Campaign::where('provider', 'gf_rewards')->where('category_id', $target->id)->count());
        $this->assertSame($this->category('資料請求')->id, $own->fresh()->category_id);
        $log = AdminAuditLog::where('action', 'campaign_category.mapping_update')->sole();
        $this->assertSame(2, $log->payload['changes'][0]['campaigns']);

        // 次の取り込みでも対応表どおり
        $this->sync([$this->gfItem('1', '先方の名前'), $this->gfItem('4', '先方の名前')]);
        $this->assertSame($target->id, Campaign::where('external_id', '4')->value('category_id'));

        // 未対応に戻すと未分類になる
        $this->asAdminHost()->actingAs($this->admin(), 'admin')->put('/campaign-categories/mappings', ['mappings' => [
            ['id' => $mapping->id, 'campaign_category_id' => ''],
        ]])->assertRedirect('/campaign-categories');
        $this->assertSame(0, Campaign::where('provider', 'gf_rewards')->whereNotNull('category_id')->count());
    }

    public function test_admin_can_update_categories_including_swapping_names_and_it_is_logged(): void
    {
        $a = $this->category('アプリインストール');
        $b = $this->category('口座開設');
        $c = $this->category('資料請求');
        $admin = $this->admin();

        $this->asAdminHost()->actingAs($admin, 'admin')->get('/campaign-categories')->assertOk()->assertSee('アプリインストール');

        $this->asAdminHost()->actingAs($admin, 'admin')->put('/campaign-categories', ['categories' => [
            ['id' => $a->id, 'name' => '口座開設', 'label' => '', 'sort_order' => '2', 'in_menu' => '1'],
            ['id' => $b->id, 'name' => 'アプリインストール', 'label' => 'アプリ', 'sort_order' => '', 'in_menu' => '0'],
            // 変えていない行は記録しない
            ['id' => $c->id, 'name' => '資料請求', 'label' => '資料請求', 'sort_order' => '', 'in_menu' => '1'],
        ]])->assertRedirect('/campaign-categories')->assertSessionHasNoErrors();

        $this->assertDatabaseHas('campaign_categories', ['id' => $a->id, 'name' => '口座開設', 'label' => null, 'sort_order' => 2]);
        $this->assertDatabaseHas('campaign_categories', ['id' => $b->id, 'name' => 'アプリインストール', 'in_menu' => false]);
        $log = AdminAuditLog::where('action', 'campaign_category.update')->sole();
        $this->assertCount(2, $log->payload['changes']);
    }

    public function test_names_must_be_unique_and_labels_are_limited(): void
    {
        $a = $this->category('アプリインストール');
        $b = $this->category('口座開設');
        $c = $this->category('資料請求');
        $admin = $this->admin();

        // 送った行どうしで重なる
        $this->asAdminHost()->actingAs($admin, 'admin')->put('/campaign-categories', ['categories' => [
            ['id' => $a->id, 'name' => '同じ'], ['id' => $b->id, 'name' => '同じ'],
        ]])->assertSessionHasErrors();
        // 送っていないカテゴリと重なる
        $this->asAdminHost()->actingAs($admin, 'admin')->put('/campaign-categories', ['categories' => [
            ['id' => $a->id, 'name' => '資料請求'],
        ]])->assertSessionHasErrors();
        $this->asAdminHost()->actingAs($admin, 'admin')->put('/campaign-categories', ['categories' => [
            ['id' => $a->id, 'name' => 'アプリインストール', 'label' => str_repeat('あ', 33)],
        ]])->assertSessionHasErrors('categories.0.label');
        $this->assertSame('アプリインストール', $a->fresh()->name);
        $this->assertSame('資料請求', $c->fresh()->name);

        // 会員向けの api. からは届かない
        $this->asApiHost()->actingAs($admin, 'admin')->get('/campaign-categories')->assertNotFound();
    }

    public function test_admin_can_add_and_delete_unused_categories(): void
    {
        $admin = $this->admin();

        $this->asAdminHost()->actingAs($admin, 'admin')->post('/campaign-categories', ['name' => 'ゲーム課金', 'label' => '課金'])
            ->assertRedirect('/campaign-categories');
        $new = CampaignCategory::where('name', 'ゲーム課金')->sole();
        $this->assertSame('課金', $new->label);
        $this->asAdminHost()->actingAs($admin, 'admin')->post('/campaign-categories', ['name' => 'ゲーム課金'])->assertSessionHasErrors('name');

        // 対応表でつないでいたものは未対応に戻る
        $mapping = CampaignCategoryMapping::create(['provider' => 'gf_rewards', 'external_name' => '課金', 'campaign_category_id' => $new->id]);
        $this->asAdminHost()->actingAs($admin, 'admin')->delete("/campaign-categories/{$new->id}")->assertRedirect('/campaign-categories');
        $this->assertDatabaseMissing('campaign_categories', ['id' => $new->id]);
        $this->assertNull($mapping->fresh()->campaign_category_id);
        $this->assertTrue(AdminAuditLog::where('action', 'campaign_category.create')->exists());
        $this->assertTrue(AdminAuditLog::where('action', 'campaign_category.delete')->exists());

        // 案件がつながっているカテゴリは消せない
        $used = $this->campaign('a1', '口座開設')->campaignCategory;
        $this->asAdminHost()->actingAs($admin, 'admin')->delete("/campaign-categories/{$used->id}")->assertSessionHasErrors('category');
        $this->assertDatabaseHas('campaign_categories', ['id' => $used->id]);
    }
}
