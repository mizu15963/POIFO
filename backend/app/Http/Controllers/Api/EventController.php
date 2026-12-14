<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventParticipant;
use App\Models\User;
use App\Services\Events\EventParticipationException;
use App\Services\Events\EventParticipationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * イベント。サイトは静的なので、一覧・詳細はブラウザから API で取得して表示する（管理画面の更新がすぐ反映される）。
 * 参加は event_participants で受け付け、参加URL（Zoom・Google Meet）は参加した会員にだけ、開催当日（開始日の0時）から返す。
 */
class EventController extends Controller
{
    /** イベント一覧（`?upcoming=1` で開催予定だけ） */
    public function index(Request $request): JsonResponse
    {
        $query = $request->boolean('upcoming') ? Event::upcoming() : Event::published();
        $events = $query->orderBy('sort_order')->orderBy('starts_at')
            ->withCount(['participants as counted_participants' => fn ($q) => $q->whereIn('status', EventParticipant::COUNTED_STATUSES)])
            ->limit(min((int) $request->query('limit', 50), 100))
            ->get();

        return response()->json(['data' => $events->map(fn (Event $e) => $this->summary($e))]);
    }

    /**
     * イベント詳細。ログイン中なら自分の参加状況も返す。
     *
     * staff_name は担当（空なら null）。join_url は参加した会員にだけ、join_url_opens_at（開始日の0時）を過ぎてから返す。
     * attendance_code は参加認証コード（数字6桁）。参加予定の本人にだけ、申し込んだ直後から返す（終了後は null）。
     */
    public function show(Request $request, Event $event): JsonResponse
    {
        abort_if($event->status === Event::STATUS_DRAFT, 404);

        $event->loadCount(['participants as counted_participants' => fn ($q) => $q->whereIn('status', EventParticipant::COUNTED_STATUSES)]);
        $participation = $this->participationOf($event, $this->member($request));
        $joined = $participation && $participation->isCounted();

        return response()->json(['data' => $this->summary($event) + [
            'body' => $event->body,
            'notes' => $event->notes,
            'staff_name' => $event->staff_name,
            'participation' => $participation?->status,
            // 参加URLは参加した会員にだけ、開催当日から見せる（終了後は出さない）
            'join_url' => $joined && $event->displayStatus() === Event::STATUS_PUBLISHED && ! $event->joinUrlOpensAt()->isFuture() ? $event->join_url : null,
            'join_url_opens_at' => $event->joinUrlOpensAt()->toIso8601String(),
            // 参加認証コード（ミーティングのチャットに送ってもらい、会員と紐付ける）。参加予定の本人にだけ、申し込んだ直後から返す
            'attendance_code' => $participation?->status === EventParticipant::STATUS_JOINED && $event->displayStatus() === Event::STATUS_PUBLISHED ? $participation->attendance_code : null,
        ]]);
    }

    /** イベントに参加する（開始前・上限人数まで） */
    public function join(Request $request, Event $event, EventParticipationService $service): JsonResponse
    {
        abort_if($event->status === Event::STATUS_DRAFT, 404);

        try {
            $service->join($event, $request->user());
        } catch (EventParticipationException $e) {
            throw ValidationException::withMessages(['event' => $e->getMessage()]);
        }

        return $this->show($request, $event->refresh());
    }

    /** 参加を取り消す（開始前だけ） */
    public function cancel(Request $request, Event $event, EventParticipationService $service): JsonResponse
    {
        abort_if($event->status === Event::STATUS_DRAFT, 404);

        try {
            $service->cancel($event, $request->user());
        } catch (EventParticipationException $e) {
            throw ValidationException::withMessages(['event' => $e->getMessage()]);
        }

        return $this->show($request, $event->refresh());
    }

    private function member(Request $request): ?User
    {
        $user = $request->user('sanctum');

        return $user instanceof User && $user->isActive() ? $user : null;
    }

    private function participationOf(Event $event, ?User $user): ?EventParticipant
    {
        return $user ? EventParticipant::query()->where('event_id', $event->id)->where('user_id', $user->id)->first() : null;
    }

    private function summary(Event $e): array
    {
        $status = $e->displayStatus();

        return [
            'id' => $e->id,
            'title' => $e->title,
            'summary' => $e->summary,
            'starts_at' => $e->starts_at->toIso8601String(),
            'ends_at' => $e->ends_at?->toIso8601String(),
            'format' => $e->format,
            'thumbnail_url' => $e->thumbnail_url,
            'status' => $status,
            'capacity' => $e->capacity,
            'remaining_seats' => $e->remainingSeats($e->counted_participants ?? null),
            'reward_points' => $e->reward_points,
            'accepting' => $status === Event::STATUS_PUBLISHED && $e->isOpenForEntry(),
        ];
    }
}
