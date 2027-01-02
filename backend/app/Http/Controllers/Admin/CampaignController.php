<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Services\Admin\AuditLogger;
use App\Services\Campaigns\CampaignCsv;
use App\Services\Campaigns\DummyCampaigns;
use App\Services\Campaigns\ManualCampaigns;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 案件の表示設定（非表示・招待URL限定・おすすめ・特集の印・並び順）と紹介報酬の設定（対象外・率の上限）（機能仕様 4.3）。
 * GF Rewards の案件の中身は取り込むので変えない。AD.TRACK・自社の案件は中身も登録・編集・CSV で変えられる（機能仕様 4.9）。
 */
class CampaignController extends Controller
{
    public const FILTERS = [
        'listed' => 'サイトに掲載中',
        'stopped' => 'ASP 側で停止・未開始',
        'removed' => '掲載終了',
        'hidden' => '非表示',
        'invite_only' => '招待URL限定',
    ];

    /** CSV の取り込みで、確認の画面から反映までの内容を置くセッションのキー（セッションは DB なので全台で共有） */
    private const IMPORT_SESSION_KEY = 'admin.campaign_import';

    public function __construct(private AuditLogger $audit, private DummyCampaigns $dummies, private ManualCampaigns $manual, private CampaignCsv $csv) {}

    public function index(Request $request): View
    {
        $filter = array_key_exists($request->query('filter'), self::FILTERS) ? $request->query('filter') : null;
        $keyword = trim((string) $request->query('q', ''));
        $providers = self::providerOptions();
        $provider = array_key_exists($request->query('provider'), $providers) ? $request->query('provider') : null;

        $query = Campaign::query()->when($provider, fn ($q) => $q->where('provider', $provider));
        match ($filter) {
            'listed' => $query->listed(),
            'stopped' => $query->whereIn('external_status', ['not_started', 'paused']),
            'removed' => $query->where('external_status', 'removed'),
            'hidden' => $query->where('is_hidden', true),
            'invite_only' => $query->where('is_invite_only', true),
            default => null,
        };
        if ($keyword !== '') {
            $query->where(fn ($q) => $q->where('name', 'like', '%'.addcslashes($keyword, '%_\\').'%')->orWhere('external_id', $keyword));
        }

        // 値は招待URL限定か（true なら一覧には出ず、招待URLからだけ見られる）
        $available = Campaign::available()->pluck('is_invite_only', 'id');

        return view('admin.campaigns.index', [
            // お気に入り数はおすすめ設定の参考にする（機能仕様 4.5）
            'campaigns' => $query->with(['tags', 'campaignCategory'])->withCount('favorites')->orderByDesc('is_featured')->orderBy('sort_order')->orderByDesc('id')->paginate(50)->withQueryString(),
            'available' => $available,
            'filter' => $filter,
            'keyword' => $keyword,
            'filters' => self::FILTERS,
            'provider' => $provider,
            'providers' => $providers,
            'tags' => Campaign::TAGS,
            'hasDummies' => $this->dummies->exists(),
        ]);
    }

    public function update(Request $request, Campaign $campaign): RedirectResponse
    {
        $data = $request->validate([
            'is_hidden' => ['boolean'],
            'is_invite_only' => ['boolean'],
            'is_featured' => ['boolean'],
            'sort_order' => ['required', 'integer', 'between:-9999,9999'],
            'tags' => ['array'],
            'tags.*' => ['string', Rule::in(array_keys(Campaign::TAGS))],
            // 紹介報酬（機能仕様 15.3）: 対象外、率の上限（%）
            'referral_excluded' => ['boolean'],
            'referral_rate_cap' => ['nullable', 'numeric', 'between:0,100', 'decimal:0,2'],
        ], [], ['referral_rate_cap' => '紹介報酬の率の上限']);
        $data['referral_excluded'] = $request->boolean('referral_excluded');
        $data['referral_rate_cap'] = $request->filled('referral_rate_cap') ? $data['referral_rate_cap'] : null;
        $data['is_hidden'] = $request->boolean('is_hidden');
        $data['is_invite_only'] = $request->boolean('is_invite_only');
        $data['is_featured'] = $request->boolean('is_featured');
        $tags = $data['tags'] ?? [];
        unset($data['tags']);

        $before = $campaign->only(['is_hidden', 'is_invite_only', 'is_featured', 'sort_order', 'referral_excluded', 'referral_rate_cap']) + ['tags' => $campaign->tagKeys()];
        DB::transaction(function () use ($campaign, $data, $tags) {
            $campaign->update($data);
            $campaign->syncTags($tags);
        });
        $after = $data + ['tags' => $campaign->tagKeys()];
        $this->audit->log(Auth::guard('admin')->user(), 'campaign.update_display', 'campaign', $campaign->id, ['before' => $before, 'after' => $after]);

        return back()->with('status', "「{$campaign->name}」の表示設定を保存しました。");
    }

    public function create(): View
    {
        return $this->form(new Campaign(['provider' => array_key_first(ManualCampaigns::providers()), 'external_status' => 'paused', 'revenue_type' => 'fixed_amount']));
    }

    public function store(Request $request): RedirectResponse
    {
        [$data, $errors] = ManualCampaigns::validate(self::input($request));
        if ($errors !== []) {
            return back()->withErrors($errors)->withInput();
        }

        // 登録した瞬間に一覧へ出ないよう、招待URL限定は登録と同時に決められるようにする（あとから変えるのは案件一覧）
        $inviteOnly = $request->boolean('is_invite_only');
        $campaign = DB::transaction(function () use ($data, $inviteOnly) {
            $campaign = $this->manual->save(null, $data);
            if ($inviteOnly) {
                $campaign->update(['is_invite_only' => true]);
            }

            return $campaign;
        });
        $this->audit->log(Auth::guard('admin')->user(), 'campaign.create', 'campaign', $campaign->id, ['after' => $data + ['is_invite_only' => $inviteOnly]]);

        if ($inviteOnly) {
            return redirect()->route('admin.campaigns.invites.index', $campaign)
                ->with('status', "「{$campaign->name}」を招待URL限定で登録しました（ID {$campaign->id}）。続けて招待URLを発行できます。".self::pointsNote($campaign));
        }

        return redirect()->route('admin.campaigns.index', ['q' => $campaign->external_id ?? $campaign->name])
            ->with('status', "「{$campaign->name}」を登録しました（ID {$campaign->id}）。".self::pointsNote($campaign));
    }

    public function edit(Campaign $campaign): View
    {
        abort_unless(ManualCampaigns::isManual($campaign->provider), 404);

        return $this->form($campaign);
    }

    /** 案件の中身を変える（表示設定は変えない）。ASP は変えられない */
    public function updateContent(Request $request, Campaign $campaign): RedirectResponse
    {
        abort_unless(ManualCampaigns::isManual($campaign->provider), 404);

        [$data, $errors] = ManualCampaigns::validate(['provider' => $campaign->provider] + self::input($request), $campaign);
        if ($errors !== []) {
            return back()->withErrors($errors)->withInput();
        }

        $before = ManualCampaigns::dataOf($campaign);
        $this->manual->save($campaign, $data);
        $this->audit->log(Auth::guard('admin')->user(), 'campaign.update_content', 'campaign', $campaign->id, ['before' => $before, 'after' => $data]);

        return redirect()->route('admin.campaigns.edit', $campaign)->with('status', "「{$campaign->name}」を保存しました。".self::pointsNote($campaign));
    }

    /** 管理画面で登録した案件を CSV で書き出す（直して取り込み直せる形） */
    public function export(): StreamedResponse
    {
        $this->audit->log(Auth::guard('admin')->user(), 'campaign.export', 'campaign', null, []);

        return $this->csv->export();
    }

    public function importForm(Request $request): View
    {
        return view('admin.campaigns.import', [
            'preview' => $request->session()->get(self::IMPORT_SESSION_KEY),
            'columns' => array_keys(CampaignCsv::COLUMNS),
            'providers' => ManualCampaigns::providers(),
            'categories' => ManualCampaigns::categories(),
        ]);
    }

    /** CSV を読んで、新規・更新・エラーを表示する（DB は変えない） */
    public function importPreview(Request $request): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:2048']], [], ['file' => 'CSV ファイル']);

        $preview = $this->csv->preview((string) file_get_contents($request->file('file')->getRealPath()));
        $preview['filename'] = substr($request->file('file')->getClientOriginalName(), 0, 200);
        $request->session()->put(self::IMPORT_SESSION_KEY, $preview);

        return redirect()->route('admin.campaigns.import');
    }

    /** 確認した内容を反映する。エラーがあれば反映しない */
    public function importApply(Request $request): RedirectResponse
    {
        $preview = $request->session()->pull(self::IMPORT_SESSION_KEY);
        if (! is_array($preview)) {
            return redirect()->route('admin.campaigns.import')->withErrors(['file' => '取り込む内容がありません。もう一度 CSV を選んでください。']);
        }

        try {
            $counts = $this->csv->apply($preview);
        } catch (\RuntimeException $e) {
            $request->session()->put(self::IMPORT_SESSION_KEY, $preview);

            return redirect()->route('admin.campaigns.import')->withErrors(['file' => $e->getMessage()]);
        } catch (QueryException $e) {
            // 確認のあとに別の操作で同じ広告ID が入ったなど。何も反映されていない
            return redirect()->route('admin.campaigns.import')->withErrors(['file' => '反映に失敗しました（何も反映していません）。もう一度 CSV を選び直してください。']);
        }

        $this->audit->log(Auth::guard('admin')->user(), 'campaign.import', 'campaign', null, $counts + [
            'filename' => $preview['filename'] ?? null,
            'campaign_ids' => array_values(array_filter(array_column($preview['rows'], 'campaign_id'))),
        ]);

        return redirect()->route('admin.campaigns.index')->with('status', "CSV を取り込みました（新規 {$counts['create']}件・更新 {$counts['update']}件）。");
    }

    private function form(Campaign $campaign): View
    {
        return view('admin.campaigns.form', [
            'campaign' => $campaign,
            'data' => ManualCampaigns::dataOf($campaign),
            'providers' => ManualCampaigns::providers(),
            'categories' => ManualCampaigns::categories(),
        ]);
    }

    /** フォームの値（日時は datetime-local の「T」を空白に） */
    private static function input(Request $request): array
    {
        $input = $request->only(['provider', 'external_id', 'click_url', 'name', 'description', 'conversion_condition', 'category', 'platform', 'icon_url', 'revenue_type', 'reward', 'incentive_rate', 'auto_reward', 'external_status', 'starts_at', 'ends_at']);
        foreach ($input as $key => $value) {
            $input[$key] = is_string($value) ? trim($value) : $value;
            if ($input[$key] === '') {
                $input[$key] = null;
            }
        }
        foreach (['starts_at', 'ends_at'] as $key) {
            if (is_string($input[$key] ?? null)) {
                $input[$key] = str_replace('T', ' ', $input[$key]);
            }
        }

        return $input;
    }

    private static function pointsNote(Campaign $campaign): string
    {
        return $campaign->max_points !== null
            ? '会員に見せるポイント: '.number_format($campaign->max_points).'P'
            : '会員に見せる率: 購入額の'.(\App\Http\Controllers\Api\CampaignController::pointsRate($campaign->conversion_actions ?? []) ?? 0).'%';
    }

    /** @return array<string, string> 絞り込みの ASP */
    public static function providerOptions(): array
    {
        return collect(ManualCampaigns::providers())->map(fn ($p) => $p['name'])->all()
            + ['gf_rewards' => 'GF Rewards', DummyCampaigns::PROVIDER => 'ダミー'];
    }

    /** 動作確認用のダミー案件を入れる（機能仕様 4.6）。ダミーがまだないときだけ入る */
    public function storeDummies(): RedirectResponse
    {
        $count = $this->dummies->insert();
        if ($count === 0) {
            return back()->withErrors(['dummy' => 'ダミー案件はすでに入っています。入れ直すときは先にすべて消してください。']);
        }

        $this->audit->log(Auth::guard('admin')->user(), 'campaign.dummy_insert', 'campaign', null, ['count' => $count]);

        return back()->with('status', "ダミー案件を{$count}件入れました。公開前に必ず消してください。");
    }

    /** ダミー案件をすべて消す。付いているお気に入りと「この案件に進む」の記録も消す */
    public function destroyDummies(): RedirectResponse
    {
        $deleted = $this->dummies->deleteAll();
        $this->audit->log(Auth::guard('admin')->user(), 'campaign.dummy_delete', 'campaign', null, $deleted);

        return back()->with('status', "ダミー案件を{$deleted['campaigns']}件消しました（お気に入り {$deleted['favorites']}件、案件への遷移記録 {$deleted['clicks']}件も削除）。");
    }
}
