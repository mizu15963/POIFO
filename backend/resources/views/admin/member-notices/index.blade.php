@extends('admin.layouts.app')
@section('title', '個別お知らせ')
@section('content')
<h1>個別お知らせ</h1>
<div class="card">
    <form method="get" action="{{ route('admin.member-notices.index') }}" class="inline">
        <div>
            <label for="uid">会員ID</label>
            <input id="uid" type="text" name="uid" value="{{ $uid }}">
        </div>
        <div>
            <label for="kind">種類</label>
            <select id="kind" name="kind">
                <option value="">すべて</option>
                @foreach (\App\Models\MemberNotice::KIND_LABELS as $value => $label)
                    <option value="{{ $value }}" @selected($kind === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div><button type="submit" class="btn-outline">表示</button></div>
    </form>
    <p class="muted">その会員だけに届くお知らせです。「運営からの連絡」以外は、ポイントや状態が変わったときに自動で送られたものです。全員に知らせるときは<a href="{{ route('admin.news.index') }}">お知らせ</a>を使ってください。</p>
</div>
<p><a class="btn" href="{{ route('admin.member-notices.create', $uid !== '' ? ['uid' => $uid] : []) }}">個別お知らせを送る</a></p>
@include('admin.partials.pager', ['paginator' => $notices])
<div class="table-wrap">
    <table>
        <thead><tr><th>送った日時</th><th>会員</th><th>種類</th><th>内容</th><th>既読</th><th>送った人</th><th></th></tr></thead>
        <tbody>
        @forelse ($notices as $n)
            <tr>
                <td>{{ $n->created_at?->format('Y/n/j H:i') }}</td>
                <td><a href="{{ route('admin.members.show', $n->user_id) }}">{{ $n->user?->display_name ?? '（表示名なし）' }}</a><div class="muted">{{ $n->user?->uid }}</div></td>
                <td>{{ \App\Models\MemberNotice::KIND_LABELS[$n->kind] ?? $n->kind }}</td>
                <td><details><summary>{{ $n->title }}</summary><div style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $n->body }}</div></details></td>
                <td>{{ $n->read_at?->format('n/j H:i') ?? '未読' }}</td>
                <td>{{ $n->creator?->name ?? '自動' }}</td>
                <td>
                    @if ($n->kind === \App\Models\MemberNotice::KIND_MESSAGE)
                        <form method="post" action="{{ route('admin.member-notices.destroy', $n) }}" onsubmit="return confirm('このお知らせを取り消しますか？ 会員の一覧から消えます。')">
                            @csrf @method('delete')
                            <button type="submit" class="btn-outline">取り消す</button>
                        </form>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="7" class="muted">個別お知らせはまだありません。</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@include('admin.partials.pager', ['paginator' => $notices])
@endsection
