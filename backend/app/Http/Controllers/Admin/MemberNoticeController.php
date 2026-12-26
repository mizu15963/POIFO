<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MemberNotice;
use App\Models\User;
use App\Services\Admin\AuditLogger;
use App\Services\Members\MemberNoticeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * 個別のお知らせの送信と、送ったもの（自動を含む）の確認（docs/specs/functional-spec.md 11.1.1、画面は A27・A28）。
 */
class MemberNoticeController extends Controller
{
    /** 1回に送れる人数 */
    public const MAX_RECIPIENTS = 100;

    public function __construct(private MemberNoticeService $notices, private AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $uid = strtolower(trim((string) $request->query('uid', '')));
        $kind = array_key_exists((string) $request->query('kind'), MemberNotice::KIND_LABELS) ? $request->query('kind') : null;

        return view('admin.member-notices.index', [
            'notices' => MemberNotice::query()->with('user', 'creator')
                ->when($kind, fn ($q) => $q->where('kind', $kind))
                ->when($uid !== '', fn ($q) => $q->whereHas('user', fn ($q) => $q->where('uid', $uid)))
                ->latest('id')->paginate(50)->withQueryString(),
            'uid' => $uid,
            'kind' => $kind,
        ]);
    }

    public function create(Request $request): View
    {
        return view('admin.member-notices.create', ['uids' => (string) $request->query('uid', '')]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'uids' => ['required', 'string', 'max:5000'],
            'title' => ['required', 'string', 'max:100'],
            'body' => ['required', 'string', 'max:5000'],
        ], [], ['uids' => '宛先の会員ID', 'title' => 'タイトル', 'body' => '本文']);

        $users = $this->recipients($data['uids']);
        $admin = Auth::guard('admin')->user();
        $sent = $this->notices->send($users, $admin, $data['title'], $data['body']);

        foreach ($sent as $notice) {
            $this->audit->log($admin, 'member_notice.send', 'user', $notice->user_id, ['notice_id' => $notice->id, 'title' => $notice->title]);
        }

        return redirect()->route('admin.member-notices.index')->with('status', $sent->count().'人にお知らせを送りました。');
    }

    /** 送り間違えたお知らせを取り消す（会員の一覧から消える）。自動のお知らせはポイントの記録と対なので消さない */
    public function destroy(MemberNotice $notice): RedirectResponse
    {
        if ($notice->kind !== MemberNotice::KIND_MESSAGE) {
            return back()->withErrors(['notice' => '取り消せるのは、管理画面から送ったお知らせだけです。']);
        }

        $this->audit->log(Auth::guard('admin')->user(), 'member_notice.delete', 'user', $notice->user_id, [
            'notice_id' => $notice->id, 'title' => $notice->title, 'read' => $notice->read_at !== null,
        ]);
        $notice->delete();

        return back()->with('status', 'お知らせを取り消しました。');
    }

    /**
     * 宛先の会員。1人でも見つからない・退会済みなら、誰にも送らずに知らせる（一部だけ届いて送り直しで重複しないように）
     *
     * @return Collection<int, User>
     */
    private function recipients(string $input): Collection
    {
        $uids = collect(preg_split('/[\s,、]+/u', strtolower($input), -1, PREG_SPLIT_NO_EMPTY))->unique()->values();
        if ($uids->isEmpty()) {
            throw ValidationException::withMessages(['uids' => '宛先の会員IDを入れてください。']);
        }
        if ($uids->count() > self::MAX_RECIPIENTS) {
            throw ValidationException::withMessages(['uids' => '1回に送れるのは'.self::MAX_RECIPIENTS.'人までです。']);
        }

        $users = User::query()->whereIn('uid', $uids)->where('status', '!=', User::STATUS_WITHDRAWN)->get();
        $missing = $uids->diff($users->pluck('uid'));
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages(['uids' => '会員が見つからない、または退会済みです（まだ誰にも送っていません）: '.$missing->implode('、')]);
        }

        return $users->toBase();
    }
}
