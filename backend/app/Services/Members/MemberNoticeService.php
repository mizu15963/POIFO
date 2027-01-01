<?php

namespace App\Services\Members;

use App\Models\Admin;
use App\Models\Conversion;
use App\Models\MemberNotice;
use App\Models\PointTransaction;
use App\Models\ReferralRank;
use App\Models\User;
use App\Models\WithdrawalRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 会員1人に宛てた個別のお知らせ（機能仕様 11.1.1）。
 *
 * 会員本人の操作以外でポイントや状態が変わったときに、変えた処理と同じトランザクションの中で呼ぶ
 * （ポイントが付いたのにお知らせがない・その逆を起こさない。変更は1回だけなので、お知らせも1通になる）。
 */
class MemberNoticeService
{
    /** 会員・本文に入れる名前（案件名・イベント名）でタイトルがあふれないようにする */
    private const TITLE_MAX = 100;

    /**
     * 管理画面から手で送る。
     *
     * @param  Collection<int, User>  $users
     * @return Collection<int, MemberNotice>
     */
    public function send(Collection $users, Admin $admin, string $title, string $body): Collection
    {
        return DB::transaction(fn () => $users->map(
            fn (User $user) => $this->create($user->id, MemberNotice::KIND_MESSAGE, $title, $body, $admin->id)
        ));
    }

    /** 管理者によるポイントの付与・減算。理由は会員のポイント履歴に出るものと同じ */
    public function pointsAdjusted(PointTransaction $t): void
    {
        $points = number_format(abs($t->points)).'P';
        $this->create(
            $t->user_id,
            MemberNotice::KIND_POINTS_ADJUSTED,
            $t->points > 0 ? "{$points}を付与しました" : "ポイントを調整しました（-{$points}）",
            ($t->points > 0 ? "運営から{$points}を付与しました。" : "運営で{$points}を差し引きました。")."\n\n理由：{$t->description}",
            $t->admin_id,
        );
    }

    /** 案件の成果（判定中・確定・否認）。保留中はまだ決まっていないので知らせない（解除したときに知らせる） */
    public function conversionChanged(Conversion $c): void
    {
        if ($c->isHeld() || ! $c->user_id) {
            return;
        }

        [$title, $note] = match ($c->status) {
            Conversion::STATUS_PENDING => ['ポイントが判定中になりました', '広告主の確認が終わると確定します。判定中のポイントは交換に使えません。'],
            Conversion::STATUS_APPROVED => ['ポイントが確定しました', 'ポイント交換に使えます。'],
            Conversion::STATUS_REJECTED => ['ポイントが否認されました', '獲得条件を満たしていないなどの理由で、広告主が否認しました。'],
        };
        // 0ポイントの扱いはメール（機能仕様 6.4）と同じ。否認の0ポイントは行を出さない
        $showPoints = $c->points > 0 || $c->status !== Conversion::STATUS_REJECTED;
        if ($c->status === Conversion::STATUS_APPROVED && $c->points <= 0) {
            $note = null;
        }

        $this->create($c->user_id, MemberNotice::KIND_CONVERSION, $title, implode("\n", array_filter([
            '案件：'.($c->campaign_name ?: '（案件名なし）'),
            $c->cv_action_name ? '成果地点：'.$c->cv_action_name : null,
            $showPoints ? 'ポイント：'.number_format($c->points).'P' : null,
            $note ? "\n".$note : null,
        ])));
    }

    /** 紹介報酬・初回特典の確定。どの友達のどの案件かは書かない（機能仕様 15.5） */
    public function referralRewarded(PointTransaction $t): void
    {
        $points = number_format($t->points).'P';
        $this->create(
            $t->user_id,
            MemberNotice::KIND_REFERRAL_REWARD,
            $t->type === PointTransaction::TYPE_REFERRAL_INITIAL ? "友達紹介の初回特典 {$points}を付与しました" : "友達紹介の紹介報酬 {$points}を付与しました",
            $t->type === PointTransaction::TYPE_REFERRAL_INITIAL
                ? "紹介したお友達が条件を達成したため、初回特典として{$points}を付与しました。"
                : "紹介したお友達の成果が確定したため、紹介報酬として{$points}を付与しました。",
        );
    }

    /** 紹介ランクが上がった（特別パートナーになったときも） */
    public function rankUp(int $userId, string $rankName, int $rateBps): void
    {
        $this->create(
            $userId,
            MemberNotice::KIND_RANK_UP,
            "紹介ランクが「{$rankName}」になりました",
            "友達紹介のランクが「{$rankName}」になりました。\nこれから確定する紹介報酬の率は".ReferralRank::formatBps($rateBps).'%です。',
        );
    }

    public function eventRewarded(PointTransaction $t, string $eventTitle): void
    {
        $points = number_format($t->points).'P';
        $this->create(
            $t->user_id,
            MemberNotice::KIND_EVENT_REWARD,
            "イベントの参加ポイント {$points}を付与しました",
            "「{$eventTitle}」へのご参加ありがとうございました。\n参加ポイントとして{$points}を付与しました。",
        );
    }

    /** サイト内で達成が分かる自社案件（機能仕様 4.10）。達成と同時に確定で付く */
    public function ownCampaignRewarded(PointTransaction $t): void
    {
        $points = number_format($t->points).'P';
        $this->create(
            $t->user_id,
            MemberNotice::KIND_CAMPAIGN_REWARD,
            "{$points}を獲得しました",
            "「{$t->description}」の達成で{$points}を付与しました。\nポイント交換に使えます。",
        );
    }

    public function pointsExpired(PointTransaction $t): void
    {
        $points = number_format(abs($t->points)).'P';
        $this->create(
            $t->user_id,
            MemberNotice::KIND_POINTS_EXPIRED,
            "有効期限が切れたポイントがあります（{$points}）",
            "有効期限が切れたため、{$points}が失効しました。\n\n{$t->description}\nポイントの有効期限は、最後にポイントを獲得した日から180日です。",
        );
    }

    public function giftIssued(WithdrawalRequest $r): void
    {
        $this->create(
            $r->user_id,
            MemberNotice::KIND_GIFT_ISSUED,
            'ポイント交換のギフトを発行しました',
            $r->exchangeMethodName().'（'.number_format($r->points)."P）のギフトを発行しました。\nマイページの交換履歴から受け取れます。"
                .($r->gift_expires_at ? "\n\n受け取り期限：".$r->gift_expires_at->timezone(config('app.timezone'))->format('Y年n月j日 H:i') : ''),
        );
    }

    /** 却下の理由（review_note）は運営内のメモなので書かない */
    public function withdrawalRejected(WithdrawalRequest $r): void
    {
        $points = number_format($r->points).'P';
        $this->create(
            $r->user_id,
            MemberNotice::KIND_WITHDRAWAL_REJECTED,
            "ポイント交換を取り消し、{$points}をお返ししました",
            '審査の結果、'.$r->exchangeMethodName()."への交換はお渡しできませんでした。\n申請いただいた{$points}は、利用可能ポイントにお戻ししました。",
        );
    }

    private function create(int $userId, string $kind, string $title, string $body, ?int $adminId = null): MemberNotice
    {
        return MemberNotice::create([
            'user_id' => $userId,
            'kind' => $kind,
            'title' => mb_substr($title, 0, self::TITLE_MAX),
            'body' => $body,
            'created_by' => $adminId,
        ]);
    }
}
