<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MemberNotice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 会員本人に宛てた個別のお知らせ（docs/specs/functional-spec.md 11.1.1）。どの API も本人の分だけを扱う。
 */
class MemberNoticeController extends Controller
{
    /**
     * 自分宛てのお知らせの一覧（新しい順に20件ずつ）。
     *
     * 本文は返さない。is_unread は、まだ一覧で見ていないもの（`POST /v1/me/notices/seen` で既読になる）。
     */
    public function index(Request $request): JsonResponse
    {
        $page = MemberNotice::query()
            ->where('user_id', $request->user()->id)
            ->latest('id')
            ->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (MemberNotice $n) => self::summary($n)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    /**
     * 自分宛てのお知らせの詳細。
     *
     * 本文はプレーンテキスト。ほかの会員宛てのもの・ないものは 404。
     */
    public function show(Request $request, int $notice): JsonResponse
    {
        $n = MemberNotice::query()->where('user_id', $request->user()->id)->findOrFail($notice);

        return response()->json(['data' => self::summary($n) + ['body' => $n->body]]);
    }

    /**
     * 自分宛てのお知らせを既読にする。
     *
     * up_to_id は一覧で見えていた一番新しいお知らせの ID。一覧を開いた後に届いたものを、見ないまま既読にしないため。
     */
    public function seen(Request $request): JsonResponse
    {
        $data = $request->validate(['up_to_id' => ['required', 'integer', 'min:1']]);

        MemberNotice::query()
            ->where('user_id', $request->user()->id)
            ->where('id', '<=', $data['up_to_id'])
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['data' => ['unread_notice_count' => $request->user()->unreadNoticeCount()]]);
    }

    /** @return array{id: int, kind: string, title: string, is_unread: bool, created_at: string|null} */
    private static function summary(MemberNotice $n): array
    {
        return [
            'id' => $n->id,
            'kind' => $n->kind,
            'title' => $n->title,
            'is_unread' => $n->read_at === null,
            'created_at' => $n->created_at?->toIso8601String(),
        ];
    }
}
