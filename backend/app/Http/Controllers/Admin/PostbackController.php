<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Conversion;
use App\Models\PostbackLog;
use App\Models\User;
use App\Services\Admin\AuditLogger;
use App\Services\AdTrack\KickbackHandler;
use App\Services\AdTrack\KickbackReceiver;
use App\Services\Afb\PostbackHandler as AfbPostbackHandler;
use App\Services\Afb\PostbackReceiver as AfbPostbackReceiver;
use App\Services\Conversions\ConversionLedger;
use App\Services\GfRewards\PostbackReceiver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use RuntimeException;

/**
 * 成果通知の受信ログと、保留した成果の確認・解除（画面仕様 A12・A13、機能仕様 6・6.5）。
 *
 * エラー時の補填: 「処理失敗」の再処理、会員不明の保留への会員の指定、確定後に違う状態の通知が届いた成果の確認。
 */
class PostbackController extends Controller
{
    public const RESULT_LABELS = [
        'granted' => '付与',
        'pending' => '判定中',
        'rejected' => '否認',
        'duplicate' => '重複（前回と同じ応答）',
        'status_conflict' => '確定後に違う状態（要確認）',
        'held' => '保留',
        'unknown_user' => '会員不明（保留）',
        'withdrawn_user' => '退会済みの会員',
        'invalid_hash' => '署名不一致',
        'invalid_params' => 'パラメータ不足・形式不正',
        'invalid_path' => 'パス違い',
        'ip_denied' => '送信元 IP 不一致',
        'error' => '処理失敗',
    ];

    /** 受信ログの ASP（受け口） */
    public const PROVIDERS = [
        'adtrack' => 'AD.TRACK',
        'afb' => 'afb',
        'gf_rewards' => 'GF Rewards',
    ];

    public function index(Request $request): View
    {
        $result = array_key_exists($request->query('result'), self::RESULT_LABELS) ? $request->query('result') : null;
        $cvId = trim((string) $request->query('cv_id', ''));
        $date = $request->date('date');
        $provider = array_key_exists($request->query('provider'), self::PROVIDERS) ? $request->query('provider') : null;

        $logs = PostbackLog::query()
            ->when($provider, fn ($q) => $q->where('provider', $provider))
            ->when($result, fn ($q) => $q->where('result', $result))
            ->when($cvId !== '', fn ($q) => $q->where('cv_id', $cvId))
            ->when($date, fn ($q) => $q->whereBetween('created_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()]))
            ->latest('id')->paginate(50)->withQueryString();

        // 通知の会員IDから会員の表示名を出す（2026-12-23 yamada さん）
        $uids = collect($logs->items())->map(fn (PostbackLog $l) => $l->memberUid())->filter()->unique()->values();
        $members = User::whereIn('uid', $uids)->get(['id', 'uid', 'display_name'])->keyBy('uid');

        return view('admin.postbacks.index', [
            'members' => $members,
            'logs' => $logs, 'provider' => $provider, 'providers' => self::PROVIDERS, 'result' => $result, 'cvId' => $cvId, 'date' => $date, 'labels' => self::RESULT_LABELS,
        ]);
    }

    public function show(PostbackLog $log): View
    {
        $uid = $log->memberUid();

        return view('admin.postbacks.show', [
            'log' => $log, 'labels' => self::RESULT_LABELS,
            'member' => $uid !== null ? User::firstWhere('uid', $uid) : null,
        ]);
    }

    public function held(): View
    {
        return view('admin.postbacks.held', [
            'conversions' => Conversion::query()->with('user')->whereNotNull('hold_reason')->orderBy('id')->get(),
            'conflicts' => Conversion::query()->with('user')->whereNotNull('conflict_status')->orderBy('conflict_at')->get(),
        ]);
    }

    /**
     * 「処理失敗」の通知を、受信ログに残っている内容でもう一度処理する。cv_id で重複を防いでいるので、
     * ASP のリトライですでに反映済みでも二重にはならない。結果は新しい受信ログとして残す。
     */
    public function reprocess(PostbackLog $log, AuditLogger $audit): RedirectResponse
    {
        $admin = Auth::guard('admin')->user();

        // 同時に押されても1回だけ処理するよう、元のログに印を付けてから処理する
        $claimed = DB::transaction(function () use ($log, $admin) {
            $locked = PostbackLog::query()->lockForUpdate()->find($log->id);
            if (! $locked?->canReprocess()) {
                return false;
            }
            $locked->forceFill(['reprocessed_at' => now(), 'reprocessed_by_admin_id' => $admin->id])->save();

            return true;
        });

        if (! $claimed) {
            return back()->withErrors(['log' => 'この受信ログは再処理できません（処理失敗ではない、または再処理済み）。']);
        }

        $newLog = new PostbackLog([
            'provider' => $log->provider,
            'method' => PostbackLog::METHOD_REPROCESS,
            'ip_address' => $log->ip_address,
        ]);
        // ASP ごとの受信の流れ（GF Rewards は署名の確認から、AD.TRACK・afb は必須項目の確認から）を通し直す
        $receiver = app(match ($log->provider) {
            KickbackHandler::PROVIDER => KickbackReceiver::class,
            AfbPostbackHandler::PROVIDER => AfbPostbackReceiver::class,
            default => PostbackReceiver::class,
        });
        $outcome = $receiver->receive($newLog, $log->params ?? []);
        $log->forceFill(['reprocess_log_id' => $newLog->id])->save();

        $audit->log($admin, 'postback.reprocess', 'postback_log', $log->id, [
            'cv_id' => $log->cv_id, 'new_log_id' => $newLog->id, 'result' => $newLog->result,
        ]);

        if ($outcome === null) {
            return redirect()->route('admin.postbacks.show', $newLog)
                ->withErrors(['log' => '再処理でも失敗しました。エラーの内容を確かめてください。']);
        }

        return redirect()->route('admin.postbacks.show', $newLog)
            ->with('status', '再処理しました（結果: '.(self::RESULT_LABELS[$newLog->result] ?? $newLog->result).'）。');
    }

    public function release(Conversion $conversion, ConversionLedger $handler, AuditLogger $audit): RedirectResponse
    {
        $reason = $conversion->hold_reason;

        try {
            $result = $handler->releaseHold($conversion->id);
        } catch (RuntimeException $e) {
            return back()->withErrors(['conversion' => $e->getMessage()]);
        }

        $audit->log(Auth::guard('admin')->user(), 'conversion.release_hold', 'conversion', $conversion->id, [
            'hold_reason' => $reason, 'points' => $conversion->points, 'transaction_status' => $result['transaction_status'],
        ]);

        return back()->with('status', "成果 {$conversion->cv_id} の保留を解除しました（台帳: ".self::transactionLabel($result['transaction_status']).'）。');
    }

    /** 会員不明で保留にした成果に、管理者が確かめた会員を付けて解除する */
    public function assign(Request $request, Conversion $conversion, ConversionLedger $handler, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['member_uid' => ['required', 'string', 'max:64']], [], ['member_uid' => '会員ID']);

        $member = User::firstWhere('uid', trim($data['member_uid']));
        if (! $member) {
            return back()->withErrors(['member_uid' => 'その会員IDの会員が見つかりません。'])->withInput();
        }

        try {
            $result = $handler->assignMemberAndRelease($conversion->id, $member);
        } catch (RuntimeException $e) {
            return back()->withErrors(['conversion' => $e->getMessage()]);
        }

        $fresh = $result['conversion'];
        $audit->log(Auth::guard('admin')->user(), 'conversion.assign_member', 'conversion', $conversion->id, [
            'external_user_id' => $conversion->external_user_id, 'user_id' => $member->id, 'points' => $conversion->points,
            'released' => $result['released'], 'hold_reason' => $fresh->hold_reason, 'transaction_status' => $result['transaction_status'],
        ]);

        if (! $result['released']) {
            return back()->with('status', "成果 {$conversion->cv_id} を会員 {$member->uid} に付けました。案件情報と合わないため、保留（"
                .(Conversion::HOLD_REASONS[$fresh->hold_reason] ?? $fresh->hold_reason).'）のままです。内容を確かめてから解除してください。');
        }

        return back()->with('status', "成果 {$conversion->cv_id} を会員 {$member->uid} に付けて、保留を解除しました（台帳: "
            .self::transactionLabel($result['transaction_status']).'）。');
    }

    /** 確定後に違う状態の通知が届いた成果を「確認済み」にする（台帳は変えない） */
    public function resolveConflict(Conversion $conversion, ConversionLedger $handler, AuditLogger $audit): RedirectResponse
    {
        try {
            $result = $handler->resolveConflict($conversion->id);
        } catch (RuntimeException $e) {
            return back()->withErrors(['conversion' => $e->getMessage()]);
        }

        $audit->log(Auth::guard('admin')->user(), 'conversion.resolve_conflict', 'conversion', $conversion->id, [
            'status' => $conversion->status, 'conflict_status' => $result['conflict_status'], 'points' => $conversion->points,
        ]);

        return back()->with('status', "成果 {$conversion->cv_id} を確認済みにしました。");
    }

    private static function transactionLabel(?string $status): string
    {
        return match ($status) {
            'confirmed' => '確定',
            'rejected' => '否認',
            default => '判定中',
        };
    }
}
