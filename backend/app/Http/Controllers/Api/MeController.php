<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\CampaignClick;
use App\Models\PointTransaction;
use App\Services\Members\MemberException;
use App\Services\Members\MemberService;
use App\Services\Points\PointBalance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class MeController extends Controller
{
    /**
     * ログイン中の会員の情報。
     *
     * uid は会員ID（問い合わせのときに伝えてもらう）。unread_news_count は全員向けのお知らせ、
     * unread_notice_count は自分宛ての個別のお知らせの未読の数（ヘッダーのバッジは両方の合計）。
     * email_registered が false の会員はメールアドレスが未登録（初回登録 S27 へ案内し、案件に進ませない。機能仕様 3.5）。
     * terms_agreed が false の会員は、いまの版の利用規約に同意していない（同じく S27 へ案内する）。
     * points_expire_on はポイントの有効期限の日（最後に確定ポイントを獲得した日から180日。利用可能ポイントが0なら null）。
     */
    public function show(Request $request, PointBalance $balance): JsonResponse
    {
        $user = $request->user();
        $points = $balance->for($user);

        return response()->json([
            'data' => [
                'uid' => $user->uid,
                'display_name' => $user->display_name,
                'avatar_url' => $user->avatar_url,
                'registered_at' => $user->created_at?->toIso8601String(),
                'points' => $points,
                'points_expire_on' => $points['available'] > 0 ? $user->pointsExpireOn()?->toDateString() : null,
                'terms_agreed' => $user->hasAgreedCurrentTerms(),
                'unread_news_count' => $user->unreadNewsCount(),
                'unread_notice_count' => $user->unreadNoticeCount(),
                'line_friend_url' => config('poifo.line.official_friend_url'),
            ] + EmailController::present($user),
        ]);
    }

    /**
     * 利用規約・プライバシーポリシーに同意する（初回登録 S27 の必須のチェック。機能仕様 3.5）。
     *
     * agree は「利用規約とプライバシーポリシーに同意し、日本国内に住む満18歳以上であることを確認しました」のチェック。
     * 同意した日時といまの版を記録する。規約の版が上がったら、次のログインで S27 に同意だけが出る。
     */
    public function agreeTerms(Request $request): JsonResponse
    {
        $request->validate(['agree' => ['accepted']], [
            'agree.accepted' => '利用規約とプライバシーポリシーへの同意と、日本国内に住む満18歳以上であることの確認が必要です。',
        ]);

        $user = $request->user();
        $user->forceFill(['terms_agreed_at' => now(), 'terms_version' => (string) config('poifo.terms_version')])->save();

        return response()->json(['data' => [
            'terms_agreed' => true,
            'terms_version' => $user->terms_version,
            'terms_agreed_at' => $user->terms_agreed_at->toIso8601String(),
        ]]);
    }

    /**
     * 案件の利用履歴（「この案件に進む」を押した記録。直近90日、新しい順に20件ずつ）。
     *
     * 成果がつかないときの問い合わせの手がかりにする。掲載が終わった案件は listed が false（案件詳細には進ませない）。
     * 招待URL限定の案件も listed は false で、まだ利用できるものは invite_only が true（招待URLから開く。機能仕様 4.11）。
     */
    public function clicks(Request $request): JsonResponse
    {
        $page = CampaignClick::query()
            ->where('user_id', $request->user()->id)
            ->where('created_at', '>=', now()->subDays(90))
            ->with('campaign:id,name,icon_url')
            ->latest('created_at')->latest('id')
            ->paginate(20);
        $available = Campaign::available()->whereIn('id', collect($page->items())->pluck('campaign_id'))->pluck('is_invite_only', 'id');

        return response()->json([
            'data' => collect($page->items())->map(fn (CampaignClick $c) => [
                'id' => $c->id,
                'campaign_id' => $c->campaign_id,
                'campaign_name' => $c->campaign?->name,
                'icon_url' => $c->campaign?->icon_url,
                'listed' => ($available[$c->campaign_id] ?? null) === false,
                'invite_only' => ($available[$c->campaign_id] ?? null) === true,
                'clicked_at' => $c->created_at?->toIso8601String(),
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function pointHistory(Request $request): JsonResponse
    {
        $page = PointTransaction::query()
            ->where('user_id', $request->user()->id)
            ->with('withdrawalRequest:id,exchange_method')
            ->latest('id')
            ->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (PointTransaction $t) => [
                'id' => $t->id,
                'type' => $t->type,
                'type_label' => PointTransaction::TYPE_LABELS[$t->type] ?? $t->type,
                'status' => $t->status,
                'points' => $t->points,
                'description' => $t->description,
                // 交換（換金）とその取り消しの行だけ。どの交換先か
                'exchange_method' => $t->withdrawalRequest?->exchange_method,
                'exchange_method_name' => $t->withdrawalRequest?->exchangeMethodName(),
                'created_at' => $t->created_at?->toIso8601String(),
                'confirmed_at' => $t->confirmed_at?->toIso8601String(),
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['ok' => true]);
    }

    /**
     * 退会する。注意事項への同意（`agree`）が必要。手続き中の換金申請があるときはできない。
     * 残りのポイントは失効し、同じ LINE アカウントでは再登録できない。
     */
    public function leave(Request $request, MemberService $members): JsonResponse
    {
        $request->validate(['agree' => ['accepted']], ['agree.accepted' => '注意事項に同意してください。']);

        try {
            $members->leave($request->user());
        } catch (MemberException $e) {
            throw ValidationException::withMessages(['leave' => $e->getMessage()]);
        }

        return $this->logout($request);
    }
}
