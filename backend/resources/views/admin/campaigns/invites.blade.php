@extends('admin.layouts.app')
@section('title', '招待URL')
@section('content')
<h1>招待URL</h1>
<div class="card">
    <h2>{{ $campaign->name }}（ID {{ $campaign->id }}）</h2>
    @if (! $campaign->is_invite_only)
        <p>この案件は招待URL限定ではありません。発行するには、<a href="{{ route('admin.campaigns.index') }}">案件一覧</a>で「招待URL限定」にチェックを入れて保存してください。</p>
    @else
        @if (! $available)
            <p><strong>いまは招待URLを開いても見られません。</strong>掲載状態が「掲載中」で、掲載期間内で、非表示でないときだけ見られます。</p>
        @endif
        <p class="muted">この案件はサイトの一覧に出ません。下の URL を開いた人だけが見られます。URL を知っていれば誰でも開けるので、渡す相手ごとに発行しておくと、1本ずつ止められます。</p>
        <form method="post" action="{{ route('admin.campaigns.invites.store', $campaign) }}" class="inline">
            @csrf
            <div><label for="label">メモ（任意。渡す相手など。会員には見えません）</label><input id="label" type="text" name="label" maxlength="100" value="{{ old('label') }}"></div>
            <div><button type="submit">招待URLを発行する</button></div>
        </form>
    @endif
</div>
@include('admin.partials.pager', ['paginator' => $invites])
<div class="table-wrap">
    <table>
        <thead><tr><th>発行日時</th><th>メモ</th><th>招待URL</th><th>状態</th><th>発行した人</th><th></th></tr></thead>
        <tbody>
        @forelse ($invites as $invite)
            <tr>
                <td>{{ $invite->created_at?->format('Y/n/j H:i') }}</td>
                <td>{{ $invite->label ?? '-' }}</td>
                <td>
                    @if ($invite->revoked_at)
                        <span class="muted">（停止した URL）</span>
                    @else
                        <div class="inline">
                            <input type="text" readonly value="{{ $invite->url() }}" aria-label="招待URL" style="min-width:320px" onclick="this.select()">
                            <button type="button" class="btn-outline" onclick="const b=this;navigator.clipboard.writeText(b.previousElementSibling.value).then(()=>{b.textContent='コピーしました'})">コピー</button>
                        </div>
                    @endif
                </td>
                <td>@if ($invite->revoked_at)<span class="badge">停止</span><div class="muted">{{ $invite->revoked_at->format('n/j H:i') }}</div>@else<span class="badge badge-paid">有効</span>@endif</td>
                <td>{{ $invite->creator?->name ?? '-' }}</td>
                <td>
                    @if (! $invite->revoked_at)
                        <form method="post" action="{{ route('admin.campaigns.invites.revoke', [$campaign, $invite]) }}" onsubmit="return confirm('この招待URLを停止しますか？ 開いても案件が見られなくなります。元には戻せません。')">
                            @csrf
                            <button type="submit" class="btn-danger">停止する</button>
                        </form>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="muted">招待URLはまだありません。</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@include('admin.partials.pager', ['paginator' => $invites])
<p><a class="btn btn-outline" href="{{ route('admin.campaigns.index', ['q' => $campaign->external_id ?? $campaign->name]) }}">案件一覧に戻る</a></p>
@endsection
