<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\CampaignCategory;
use App\Models\CampaignCategoryMapping;
use App\Services\Admin\AuditLogger;
use App\Services\Campaigns\CategoryMappings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * A18 カテゴリ（機能仕様 4.7）。ポイフォのカテゴリの追加・名前・表示名・並び・メニューに出すか・削除と、
 * 案件一覧 API から取り込む ASP のカテゴリ名の対応表。
 */
class CampaignCategoryController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index(): View
    {
        $mappings = $this->mappingRows();

        return view('admin.campaign-categories.index', [
            'rows' => $this->rows(),
            'mappings' => $mappings,
            'unmapped' => $mappings->whereNull('mapping.campaign_category_id')->count(),
            'categoryOptions' => CampaignCategory::orderBy('name')->pluck('name', 'id'),
            'providerNames' => CampaignController::providerOptions(),
        ]);
    }

    /** 名前・表示名・並び・メニューに出すかをまとめて保存する */
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'categories' => ['required', 'array', 'max:500'],
            'categories.*.id' => ['required', 'integer', 'distinct', Rule::exists('campaign_categories', 'id')],
            'categories.*.name' => ['required', 'string', 'max:64', 'distinct'],
            'categories.*.label' => ['nullable', 'string', 'max:32'],
            'categories.*.sort_order' => ['nullable', 'integer', 'between:-9999,9999'],
            'categories.*.in_menu' => ['nullable', 'boolean'],
        ], [
            'categories.*.name.distinct' => '同じ名前のカテゴリは作れません。',
        ], [
            'categories.*.name' => '名前',
            'categories.*.label' => '表示名',
            'categories.*.sort_order' => '並び順',
        ]);

        // 名前の入れ替え（A↔B）も通るように、送られてこなかったカテゴリとの重なりだけ調べる
        $ids = array_column($data['categories'], 'id');
        $names = array_map(fn ($r) => trim($r['name']), $data['categories']);
        $taken = CampaignCategory::whereNotIn('id', $ids)->whereIn('name', $names)->pluck('name');
        if ($taken->isNotEmpty()) {
            return back()->withInput()->withErrors(['categories' => '同じ名前のカテゴリがすでにあります: '.$taken->implode('・')]);
        }

        $changes = [];
        DB::transaction(function () use ($data, &$changes) {
            $categories = CampaignCategory::whereIn('id', array_column($data['categories'], 'id'))->lockForUpdate()->get()->keyBy('id');
            $updates = [];
            foreach ($data['categories'] as $row) {
                $category = $categories[$row['id']];
                $values = [
                    'name' => trim($row['name']),
                    'label' => trim((string) ($row['label'] ?? '')) ?: null,
                    'sort_order' => isset($row['sort_order']) && $row['sort_order'] !== '' ? (int) $row['sort_order'] : null,
                    'in_menu' => (bool) ($row['in_menu'] ?? false),
                ];
                $before = $category->only(['name', 'label', 'sort_order', 'in_menu']);
                if ($before == $values) {
                    continue;
                }
                $updates[] = [$category, $values];
                $changes[] = ['id' => $category->id, 'before' => $before, 'after' => $values];
            }
            // 名前の一意を保ったまま入れ替えられるよう、名前を変えるものはいったん仮の名前にする
            foreach ($updates as [$category, $values]) {
                if ($category->name !== $values['name']) {
                    $category->forceFill(['name' => '__renaming_'.$category->id])->save();
                }
            }
            foreach ($updates as [$category, $values]) {
                $category->fill($values)->save();
            }
        });

        if ($changes) {
            $this->audit->log(Auth::guard('admin')->user(), 'campaign_category.update', payload: ['changes' => $changes]);
        }

        return redirect()->route('admin.campaign-categories.index')->with('status', $changes ? 'カテゴリを保存しました。' : '変更はありませんでした。');
    }

    /** カテゴリを足す */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:64', Rule::unique('campaign_categories', 'name')],
            'label' => ['nullable', 'string', 'max:32'],
        ], [
            'name.unique' => '同じ名前のカテゴリがすでにあります。',
        ], [
            'name' => '名前',
            'label' => '表示名',
        ]);

        $category = CampaignCategory::create([
            'name' => trim($data['name']),
            'label' => trim((string) ($data['label'] ?? '')) ?: null,
            'in_menu' => true,
        ]);
        $this->audit->log(Auth::guard('admin')->user(), 'campaign_category.create', payload: $category->only(['id', 'name', 'label']));

        return redirect()->route('admin.campaign-categories.index')->with('status', "カテゴリ「{$category->name}」を足しました。");
    }

    /** カテゴリを消す。案件がつながっているカテゴリは消せない。対応表でつないでいたものは未対応に戻る */
    public function destroy(CampaignCategory $category): RedirectResponse
    {
        $result = DB::transaction(function () use ($category) {
            $category = CampaignCategory::lockForUpdate()->findOrFail($category->id);
            if (Campaign::where('category_id', $category->id)->exists()) {
                return null;
            }
            $mappings = CampaignCategoryMapping::where('campaign_category_id', $category->id)->count();
            $category->delete();

            return $mappings;
        });

        if ($result === null) {
            return back()->withErrors(['category' => "「{$category->name}」には案件がつながっているので消せません。"]);
        }

        $this->audit->log(Auth::guard('admin')->user(), 'campaign_category.delete', payload: ['id' => $category->id, 'name' => $category->name, 'unmapped' => $result]);

        return redirect()->route('admin.campaign-categories.index')->with('status', "カテゴリ「{$category->name}」を消しました。");
    }

    /** 対応表をまとめて保存し、変えた対応の案件のカテゴリをその場で付け直す */
    public function updateMappings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'mappings' => ['required', 'array', 'max:1000'],
            'mappings.*.id' => ['required', 'integer', 'distinct', Rule::exists('campaign_category_mappings', 'id')],
            'mappings.*.campaign_category_id' => ['nullable', 'integer', Rule::exists('campaign_categories', 'id')],
        ], [], [
            'mappings.*.campaign_category_id' => '対応先のカテゴリ',
        ]);

        $changes = [];
        DB::transaction(function () use ($data, &$changes) {
            $mappings = CampaignCategoryMapping::whereIn('id', array_column($data['mappings'], 'id'))->lockForUpdate()->get()->keyBy('id');
            foreach ($data['mappings'] as $row) {
                $mapping = $mappings[$row['id']];
                $to = isset($row['campaign_category_id']) && $row['campaign_category_id'] !== '' ? (int) $row['campaign_category_id'] : null;
                $from = $mapping->campaign_category_id;
                if ($from === $to) {
                    continue;
                }
                $mapping->forceFill(['campaign_category_id' => $to])->save();
                $changes[] = [
                    'provider' => $mapping->provider, 'external_name' => $mapping->external_name,
                    'before' => $from, 'after' => $to, 'campaigns' => CategoryMappings::apply($mapping),
                ];
            }
        });

        if ($changes) {
            $this->audit->log(Auth::guard('admin')->user(), 'campaign_category.mapping_update', payload: ['changes' => $changes]);
        }

        $count = array_sum(array_column($changes, 'campaigns'));

        return redirect()->route('admin.campaign-categories.index')
            ->with('status', $changes ? "対応表を保存しました（案件 {$count} 件のカテゴリを付け直しました）。" : '変更はありませんでした。');
    }

    /**
     * カテゴリの行。並びは会員サイトと同じ（並び順 → 掲載中の件数の多い順 → 名前）。
     *
     * @return Collection<int, array{category: CampaignCategory, listed: int, total: int}>
     */
    private function rows(): Collection
    {
        $total = Campaign::whereNotNull('category_id')->selectRaw('category_id, COUNT(*) as count')->groupBy('category_id')->pluck('count', 'category_id');
        $listed = Campaign::listed()->whereNotNull('category_id')->selectRaw('category_id, COUNT(*) as count')->groupBy('category_id')->pluck('count', 'category_id');

        return CampaignCategory::all()->map(fn (CampaignCategory $c) => [
            'category' => $c,
            'listed' => (int) ($listed[$c->id] ?? 0),
            'total' => (int) ($total[$c->id] ?? 0),
        ])->sort(fn ($a, $b) => [$a['category']->sort_order === null, $a['category']->sort_order, -$a['listed'], $a['category']->name]
            <=> [$b['category']->sort_order === null, $b['category']->sort_order, -$b['listed'], $b['category']->name])->values();
    }

    /**
     * 対応表の行（未対応を先に、ASP・名前順）と、取り込み済みの案件の件数。
     *
     * @return Collection<int, array{mapping: CampaignCategoryMapping, total: int}>
     */
    private function mappingRows(): Collection
    {
        $counts = Campaign::whereNotNull('category')
            ->selectRaw('provider, category, COUNT(*) as count')->groupBy('provider', 'category')->get()
            ->mapWithKeys(fn ($r) => [$r->provider."\0".$r->category => (int) $r->count]);

        return CampaignCategoryMapping::orderByRaw('campaign_category_id IS NOT NULL')->orderBy('provider')->orderBy('external_name')->get()
            ->map(fn (CampaignCategoryMapping $m) => [
                'mapping' => $m,
                'total' => $counts[$m->provider."\0".$m->external_name] ?? 0,
            ]);
    }
}
