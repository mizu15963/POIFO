<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\CampaignCategory;
use App\Models\CampaignClick;
use App\Models\CampaignInvite;
use App\Models\Conversion;
use App\Models\Favorite;
use App\Models\MaintenanceSchedule;
use App\Models\User;
use App\Services\Afb\PostbackHandler as AfbPostbackHandler;
use App\Services\Campaigns\CampaignInvites;
use App\Services\Campaigns\ManualCampaigns;
use App\Services\Campaigns\OwnCampaignRewards;
use App\Support\ClientIp;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CampaignController extends Controller
{
    /**
     * 掲載中の案件の一覧（20件ずつ、最大50件）。
     *
     * ログイン中なら各案件の is_favorite（お気に入り登録済みか）を返す。未ログインでは常に false。
     *
     * points は成果地点のうち最大の定額（定率だけの案件は null）。points_is_max が true の案件（成果地点が2つ以上・定率を含む）だけ、画面で「最大」を付ける。
     *
     * トップの案件メニュー（機能仕様 4.2）から: featured=1 でおすすめだけ、tag= で特集の印が付いた案件だけ、
     * sort=points でポイントの多い順（高還元。ポイントが決まっていない定率の案件は最後）。
     *
     * user_platforms は対応端末（ios / android / pc）、actions は成果地点（name・points（定率は null）・approve_days）。案件一覧の「詳しく表示」で使う。
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'tag' => ['nullable', 'string', Rule::in(array_keys(Campaign::TAGS))],
            'sort' => ['nullable', 'string', Rule::in(['points'])],
        ]);

        $member = self::member($request);
        $query = Campaign::listed()->notCompletedBy($member)->with('campaignCategory');
        if ($request->query('sort') === 'points') {
            // MySQL・SQLite とも NULL は昇順で先に来るので、NULL かどうかで先に並べて定率を最後にする
            $query->orderByRaw('max_points IS NULL')->orderByDesc('max_points');
        }
        $query->orderByDesc('is_featured')->orderBy('sort_order')->orderByDesc('id');

        if ($request->boolean('featured')) {
            $query->where('is_featured', true);
        }

        if ($tag = $request->query('tag')) {
            $query->tagged($tag);
        }

        if ($category = $request->query('category')) {
            // カテゴリの名前で絞る（機能仕様 4.7）。ない名前なら0件
            $query->whereIn('category_id', CampaignCategory::where('name', (string) $category)->select('id'));
        }

        $page = $query->paginate(min((int) $request->query('per_page', 20), 50));
        $favoriteIds = self::favoriteIdsOf($member, collect($page->items())->pluck('id')->all());

        return response()->json([
            'data' => collect($page->items())->map(fn (Campaign $c) => self::summary($c) + ['is_favorite' => isset($favoriteIds[$c->id])]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    /**
     * 掲載中の案件があるカテゴリの一覧。name はカテゴリの名前（案件一覧の category= に渡す値）、label はメニューのボタンに出す表示名、in_menu はメニューに出すか（機能仕様 4.7）。
     * 並びは管理画面の並び順（決めたものが先、小さい順）→ 件数の多い順 → 名前順。カテゴリのない（未分類の）案件は数えない。
     */
    public function categories(Request $request): JsonResponse
    {
        $counts = Campaign::listed()->notCompletedBy(self::member($request))->whereNotNull('category_id')
            ->selectRaw('category_id, COUNT(*) as count')->groupBy('category_id')
            ->pluck('count', 'category_id');
        $categories = CampaignCategory::whereIn('id', $counts->keys())->get();
        $order = fn (CampaignCategory $c) => [$c->sort_order === null, $c->sort_order, -(int) $counts[$c->id], $c->name];

        $data = $categories->sort(fn ($a, $b) => $order($a) <=> $order($b))->values()
            ->map(fn (CampaignCategory $c) => [
                'name' => $c->name,
                'label' => $c->displayLabel(),
                'count' => (int) $counts[$c->id],
                'in_menu' => $c->in_menu,
            ]);

        return response()->json(['data' => $data]);
    }

    /**
     * 案件の詳細。ログイン中なら is_favorite（お気に入り登録済みか）を返す。
     *
     * auto_reward はサイト内で達成すると自動でポイントが付く自社案件の種類（email_verification = メールアドレスの確認。ふつうの案件は null）。
     * is_completed が true なら、ログイン中の会員はもう達成していてポイントは付かない。
     *
     * is_invite_only が true の案件は一覧に出ず、招待URLの invite=（トークン）がないと 404（機能仕様 4.11）。
     *
     * points・points_is_max は一覧と同じ（points_is_max が true のときだけ画面で「最大」を付ける）。
     */
    #[QueryParameter('invite', description: '招待URLのトークン（招待URL限定の案件だけ）', type: 'string')]
    public function show(Request $request, Campaign $campaign): JsonResponse
    {
        $invite = CampaignInvites::tokenFrom($request);
        abort_unless(Campaign::viewable($invite)->whereKey($campaign->id)->exists(), 404);
        $member = self::member($request);
        $favoriteIds = self::favoriteIdsOf($member, [$campaign->id]);

        // actions は一覧より詳しく（説明付き）返すので、summary の actions を上書きする
        return response()->json(['data' => array_merge(self::summary($campaign), [
            'is_favorite' => isset($favoriteIds[$campaign->id]),
            /** @var string|null */
            'auto_reward' => $campaign->auto_reward,
            'is_invite_only' => (bool) $campaign->is_invite_only,
            'is_completed' => OwnCampaignRewards::isCompleted($campaign, $member),
            'description' => $campaign->description,
            'conversion_condition' => $campaign->conversion_condition,
            'actions' => collect($campaign->conversion_actions ?? [])->map(fn (array $a) => [
                'name' => $a['name'] ?? null,
                'description' => $a['description'] ?? null,
                'points' => isset($a['incentive']['amount']) ? (int) floor($a['incentive']['amount']) : null,
                'points_rate' => ManualCampaigns::isManual($campaign->provider) && ! isset($a['incentive']['amount']) && is_numeric($a['incentive']['rate'] ?? null)
                    ? (float) $a['incentive']['rate'] : null,
                'approve_days' => $a['approve_conversion_limit_days'] ?? null,
            ])->values(),
        ])]);
    }

    /**
     * 案件へ遷移する。ASP の計測リンクに自社の会員ID（uid）を付けてリダイレクトする。
     * ログインしていないとポイントが付かないので、認証必須。招待URL限定の案件は、詳細と同じく invite= が要る。
     */
    #[QueryParameter('invite', description: '招待URLのトークン（招待URL限定の案件だけ）', type: 'string')]
    public function click(Request $request, Campaign $campaign): RedirectResponse
    {
        $invite = CampaignInvites::tokenFrom($request);
        abort_unless(Campaign::viewable($invite)->whereKey($campaign->id)->exists(), 404);

        $user = $request->user();
        abort_unless($user->isActive(), 403);

        // メールアドレスを入れて規約に同意するまで案件に進めない（機能仕様 3.5）。登録後は案件詳細に戻す
        if ($user->needsWelcome()) {
            return redirect()->away(config('poifo.front_url').'/welcome/?'.http_build_query(['back' => CampaignInvite::detailPath($campaign->id, $invite)]));
        }

        // メンテナンスの直前は案件に進ませない（途中で止まって成果が付かないのを防ぐ。機能仕様 9.5）。案件詳細に戻すと一時停止の表示が出る
        if (MaintenanceSchedule::campaignsStoppedNow()) {
            return redirect()->away(config('poifo.front_url').CampaignInvite::detailPath($campaign->id, $invite));
        }

        CampaignClick::create([
            'user_id' => $user->id,
            'campaign_id' => $campaign->id,
            'ip_address' => ClientIp::forLog($request),
            'user_agent' => substr((string) $request->userAgent(), 0, 1000),
        ]);

        return redirect()->away(self::trackingUrl($campaign, $user));
    }

    /**
     * 計測リンクに ASP ごとのパラメータを付ける（機能仕様 4.4）。
     * - GF Rewards: user_id=<uid>、media_session_1=list（成果通知でそのまま返る。入口の印。機能仕様 4.8）
     * - AD.TRACK: suid=<uid>（会員）、sad=<ポイフォの案件ID>（案件）。どちらもキックバックでそのまま返る（機能仕様 6.6）
     * - afb: paid=<uid><ポイフォの案件ID>（自由に使える値が1つだけなので、つなげて入れる。機能仕様 6.7）
     * - 自社: 何も付けない
     */
    public static function trackingUrl(Campaign $campaign, User $user): string
    {
        $params = match (config("poifo.providers.{$campaign->provider}.link_params")) {
            'adtrack' => ['suid' => $user->uid, 'sad' => (string) $campaign->id],
            'afb' => ['paid' => AfbPostbackHandler::paidFor($campaign, $user)],
            'none' => [],
            default => ['user_id' => $user->uid, 'media_session_1' => Conversion::ENTRY_LIST],
        };

        if ($params === []) {
            return $campaign->click_url;
        }

        $separator = str_contains($campaign->click_url, '?') ? '&' : '?';

        return $campaign->click_url.$separator.http_build_query($params);
    }

    /**
     * オファーウォール（GF Rewards のサイト）へ移る（機能仕様 4.8）。
     *
     * 会員サイトのバナーのリンク先。URL に会員ID（uid）と、API キーを使う digest が要るので、サーバで作って転送する。
     * 入口の印として media_session_1=ow を付ける（成果通知でそのまま返る）。コンテンツIDが未設定なら 404。
     */
    public function offerwall(Request $request): RedirectResponse
    {
        $contentId = (string) config('poifo.gf_rewards.offerwall_content_id');
        $apiKey = (string) config('poifo.gf_rewards.api_key');
        abort_if($contentId === '' || $apiKey === '', 404);

        $user = $request->user();
        abort_unless($user->isActive(), 403);

        // 案件一覧と同じく、メールアドレスを入れるまで進めない（機能仕様 3.5）。登録後はトップに戻す
        if ($user->needsWelcome()) {
            return redirect()->away(config('poifo.front_url').'/welcome/?'.http_build_query(['back' => '/']));
        }

        // メンテナンスの直前は進ませない（機能仕様 9.5）。トップに戻すと上部に予定が出ている
        if (MaintenanceSchedule::campaignsStoppedNow()) {
            return redirect()->away(config('poifo.front_url').'/');
        }

        return redirect()->away(self::offerwallUrl($user->uid, $contentId, $apiKey));
    }

    /** https://ow-gf-rewards.com/<コンテンツID>?userId=<uid>&digest=<SHA-256(uid;コンテンツID;APIキー)>&media_session_1=ow */
    public static function offerwallUrl(string $uid, string $contentId, string $apiKey): string
    {
        return rtrim((string) config('poifo.gf_rewards.offerwall_url'), '/').'/'.rawurlencode($contentId).'?'.http_build_query([
            'userId' => $uid,
            'digest' => hash('sha256', $uid.';'.$contentId.';'.$apiKey),
            'media_session_1' => Conversion::ENTRY_OFFERWALL,
        ]);
    }

    /** 公開の API でも、Cookie でログインしていれば会員を返す（停止・退会した会員は未ログイン扱い） */
    private static function member(Request $request): ?User
    {
        $user = $request->user('sanctum');

        return $user instanceof User && $user->isActive() ? $user : null;
    }

    /**
     * 指定した案件のうち、会員がお気に入りにしているものの ID（キーが案件 ID）
     *
     * @param  list<int>  $campaignIds
     * @return array<int, int>
     */
    private static function favoriteIdsOf(?User $user, array $campaignIds): array
    {
        if (! $user || $campaignIds === []) {
            return [];
        }

        return Favorite::query()->where('user_id', $user->id)->whereIn('campaign_id', $campaignIds)
            ->pluck('campaign_id')->flip()->all();
    }

    /**
     * 案件カードに出す項目（お気に入り一覧でも使う）
     *
     * points_is_max: points の前に「最大」を付けるか。成果地点が2つ以上の案件と、定率の成果地点を含む案件だけ true。
     * 1つの成果地点で額が決まる案件に「最大」と書くと、景品表示法の有利誤認にあたるおそれがあるため付けない（2026-11-29 yamada さん）。
     *
     * @return array{id: int, name: string, category: string|null, platform: string|null, icon_url: string|null, points: int|null, points_is_max: bool, points_rate: float|null, is_featured: bool, ends_at: string|null}
     */
    public static function summary(Campaign $c): array
    {
        $actions = $c->conversion_actions ?? [];

        return [
            'id' => $c->id,
            'name' => $c->name,
            // ポイフォのカテゴリの名前（未分類は null。機能仕様 4.7）
            'category' => $c->campaignCategory?->name,
            'platform' => $c->platform,
            'icon_url' => $c->icon_url,
            'points' => $c->max_points,
            'points_is_max' => self::pointsIsMax($actions),
            // 管理画面で登録した定率の案件の、会員に付く率（購入額の◯%。機能仕様 5.4）。それ以外は null
            // （GF Rewards の incentive.rate は単位が違う（0.01 = 1%）ので使わない）
            'points_rate' => $c->max_points === null && ManualCampaigns::isManual($c->provider) ? self::pointsRate($actions) : null,
            'is_featured' => $c->is_featured,
            'ends_at' => $c->ends_at?->toIso8601String(),
            // 案件一覧の「詳しく表示」で出す（2026-12-20）。対応端末（ios / android / pc）と、成果地点の名前・ポイント・判定までの日数
            'user_platforms' => array_values($c->user_platforms ?? []),
            'actions' => collect($actions)->map(fn (array $a) => [
                'name' => $a['name'] ?? null,
                'points' => isset($a['incentive']['amount']) ? (int) floor($a['incentive']['amount']) : null,
                'approve_days' => $a['approve_conversion_limit_days'] ?? null,
            ])->values()->all(),
        ];
    }

    /** 成果地点の率（incentive.rate、%）のうち最大のもの。率のない案件は null */
    public static function pointsRate(array $actions): ?float
    {
        $rates = array_filter(array_map(fn ($a) => is_array($a) ? ($a['incentive']['rate'] ?? null) : null, $actions), 'is_numeric');

        return $rates ? (float) max($rates) : null;
    }

    /** 「最大」を付けるか（summary の points_is_max）。額のない成果地点は定率とみなす */
    public static function pointsIsMax(array $actions): bool
    {
        if (count($actions) >= 2) {
            return true;
        }

        return collect($actions)->contains(fn ($a) => ! isset($a['incentive']['amount']));
    }
}
