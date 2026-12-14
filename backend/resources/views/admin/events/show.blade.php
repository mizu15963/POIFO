@extends('admin.layouts.app')
@section('title', $event->title)
@section('content')
<h1>{{ $event->title }}</h1>
<div class="card">
    <p>
        {{ $event->starts_at->format('Y/n/j H:i') }}@if ($event->ends_at) 〜 {{ $event->ends_at->format('Y/n/j H:i') }}@endif
        ／ {{ \App\Models\Event::STATUS_LABELS[$event->status] }}
        @if ($event->displayStatus() !== $event->status)（終了日時を過ぎたので「終了」として表示中）@endif
        ／ 参加 {{ number_format($counted) }}{{ $event->capacity ? ' / '.number_format($event->capacity) : '' }} 人
        ／ 参加ポイント {{ number_format($event->reward_points) }}
        @if ($event->staff_name)／ 担当 {{ $event->staff_name }}@endif
    </p>
    <p class="muted">{{ $event->summary }}</p>
    <div class="inline">
        <div><a class="btn" href="{{ route('admin.events.edit', $event) }}">編集</a></div>
        <div><a class="btn btn-outline" href="{{ route('admin.events.export', $event) }}">参加者の CSV</a></div>
        @if ($event->status === \App\Models\Event::STATUS_DRAFT)
            <form method="post" action="{{ route('admin.events.destroy', $event) }}" onsubmit="return confirm('このイベントを削除します。よろしいですか？')">
                @csrf @method('delete')
                <button type="submit" class="btn-danger">削除</button>
            </form>
        @endif
    </div>
</div>

<h2>参加者</h2>
<div class="card">
    <p>
        申込者 <strong>{{ number_format($counted) }}</strong> 人
        ／ 開始時・終了時とも確認 <strong>{{ number_format($confirmedCount) }}</strong> 人（付与予定 {{ number_format($confirmedCount * $event->reward_points) }}P）
        ／ 参加済み <strong>{{ number_format($attendedCount) }}</strong> 人（付与済み {{ number_format($attendedCount * $event->reward_points) }}P）
    </p>
    <form method="post" action="{{ route('admin.events.check-by-code', $event) }}" class="inline">
        @csrf
        <div>
            <label for="code">チャットで届いた認証コード</label>
            <input id="code" name="code" inputmode="numeric" autocomplete="off" maxlength="20" placeholder="6桁の数字" autofocus>
        </div>
        <div>
            <label for="point">確認の種類</label>
            <select id="point" name="point">
                @foreach (\App\Models\EventParticipant::PRESENCE_LABELS as $value => $label)
                    <option value="{{ $value }}" @selected(session('point', 'start') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div><button type="submit">確認を付ける</button></div>
    </form>
    <p class="muted">会員はミーティングのチャットに6桁の認証コードを送ります。開始時と終了時にそれぞれコードを入れて確認を付けてください。同じコードが2回届いたときはお知らせします。</p>
</div>
<div class="card">
    <form method="get" action="{{ route('admin.events.show', $event) }}" class="inline">
        <div>
            <label for="status">状態</label>
            <select id="status" name="status">
                <option value="">すべて</option>
                @foreach (\App\Models\EventParticipant::STATUS_LABELS as $value => $label)
                    <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div><button type="submit" class="btn-outline">表示</button></div>
    </form>
    <p class="muted">イベントのあと、開始時・終了時の確認がそろった人を選んで「参加済みにする」を押すと、参加ポイントをその場で確定で付与します（1人1回）。付けた結果は戻せません。</p>
</div>
<form method="post" action="{{ route('admin.events.check', $event) }}">
    @csrf
    <div class="table-wrap">
        <table>
            <thead><tr>
                <th><input type="checkbox" aria-label="すべて選択" onclick="document.querySelectorAll('.row-check').forEach(c => c.checked = this.checked)"></th>
                <th>会員</th><th>認証コード</th><th>状態</th><th>開始時</th><th>終了時</th><th>参加日時</th><th>承認日時</th>
            </tr></thead>
            <tbody>
            @forelse ($participants as $p)
                <tr>
                    <td><input class="row-check" type="checkbox" name="ids[]" value="{{ $p->id }}" @disabled($p->status !== 'joined')></td>
                    <td><a href="{{ route('admin.members.show', $p->user_id) }}">{{ $p->user?->display_name ?? '（表示名なし）' }}</a><div class="muted">{{ $p->user?->uid }}</div></td>
                    <td><code>{{ $p->attendance_code }}</code></td>
                    <td>{{ \App\Models\EventParticipant::STATUS_LABELS[$p->status] }}</td>
                    <td>@if ($p->start_checked_at)✓ {{ $p->start_checked_at->format('H:i') }}@else<span class="muted">未確認</span>@endif</td>
                    <td>@if ($p->end_checked_at)✓ {{ $p->end_checked_at->format('H:i') }}@else<span class="muted">未確認</span>@endif</td>
                    <td>{{ $p->joined_at->format('n/j H:i') }}@if ($p->cancelled_at)<div class="muted">取り消し {{ $p->cancelled_at->format('n/j H:i') }}</div>@endif</td>
                    <td>{{ $p->checked_at?->format('n/j H:i') }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="muted">参加者はいません。</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card inline" style="margin-top:16px">
        <div><button type="submit" name="action" value="start" class="btn-outline">開始時の確認を付ける</button></div>
        <div><button type="submit" name="action" value="end" class="btn-outline">終了時の確認を付ける</button></div>
        <div><button type="submit" name="action" value="start_off" class="btn-outline">開始時の確認を外す</button></div>
        <div><button type="submit" name="action" value="end_off" class="btn-outline">終了時の確認を外す</button></div>
    </div>
    <div class="card inline">
        <div><button type="submit" name="action" value="attended" onclick="return confirm('選んだ人を参加済みにして、参加ポイントを付与します（開始時・終了時の確認がそろった人だけ）。よろしいですか？')">選んだ人を参加済みにする</button></div>
        <div><button type="submit" name="action" value="absent" class="btn-outline">選んだ人を不参加にする</button></div>
    </div>
</form>
@endsection
