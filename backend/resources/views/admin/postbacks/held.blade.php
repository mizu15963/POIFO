@extends('admin.layouts.app')
@section('title', '保留した成果')
@section('content')
<h1>保留した成果</h1>
<div class="card">
    <p class="muted">成果通知の内容が案件情報と合わなかったため、ポイントを確定していない成果です。GF Rewards の管理画面などで内容を確かめてから「保留を解除」してください。
    解除すると、承認済みの成果は通知ポイントで確定し、未承認の成果は判定中のまま承認を待ちます。退会済みの会員の成果は解除できません。</p>
    <p class="muted">「存在しない会員」の成果は、GF Rewards の管理画面などで本来の会員を確かめ、その会員の会員ID（会員一覧の「会員ID」）を入れて「この会員に付けて解除」してください。
    会員を付けたあとで案件情報と合わないときは、その理由で保留のまま残ります。</p>
</div>
<div class="table-wrap">
    <table>
        <thead><tr><th>ID</th><th>保留日時</th><th>理由 / 入口</th><th>会員</th><th>案件 / 成果地点</th><th>状態</th><th>通知ポイント</th><th>案件情報のポイント</th><th></th></tr></thead>
        <tbody>
        @forelse ($conversions as $c)
            <tr>
                <td>{{ $c->id }}<div class="muted">{{ \App\Services\Campaigns\ManualCampaigns::providerName($c->provider) }} {{ $c->cv_id }}</div></td>
                <td>{{ $c->held_at?->format('Y/n/j H:i') }}</td>
                <td>{{ \App\Models\Conversion::HOLD_REASONS[$c->hold_reason] ?? $c->hold_reason }}<div class="muted">{{ \App\Models\Conversion::ENTRIES[$c->entry] ?? $c->entry }}</div></td>
                <td>@if ($c->user)<a href="{{ route('admin.members.show', $c->user) }}">{{ $c->user->display_name ?? $c->user->uid }}</a>@else<span class="muted">{{ $c->external_user_id }}（不明）</span>@endif</td>
                <td>{{ $c->campaign_name }}<div class="muted">{{ $c->external_campaign_id }} / {{ $c->cv_action_id }} {{ $c->cv_action_name }}</div></td>
                <td>{{ ['pending' => '未承認', 'approved' => '承認', 'rejected' => '否認'][$c->status] ?? $c->status }}</td>
                <td class="num">{{ number_format($c->points) }}</td>
                <td class="num">{{ $c->expected_points !== null ? number_format($c->expected_points) : '-' }}</td>
                <td>
                    @if (! $c->user && $c->hold_reason === 'unknown_user')
                        <form method="post" action="{{ route('admin.conversions.assign', $c) }}" onsubmit="return confirm('入力した会員にこの成果を付けて、保留を解除します。承認済みなら通知ポイントで確定します。よろしいですか？')">
                            @csrf
                            <label for="member_uid_{{ $c->id }}" class="muted">会員ID</label>
                            <input id="member_uid_{{ $c->id }}" type="text" name="member_uid" required maxlength="64" style="width:14em">
                            <button type="submit">この会員に付けて解除</button>
                        </form>
                    @else
                        <form method="post" action="{{ route('admin.conversions.release', $c) }}" onsubmit="return confirm('この成果の保留を解除します。承認済みなら通知ポイントで確定します。よろしいですか？')">
                            @csrf
                            <button type="submit" @disabled(! $c->user)>保留を解除</button>
                        </form>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="9" class="muted">保留中の成果はありません。</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

<h2 id="conflicts">確定後に違う状態の通知が届いた成果</h2>
<div class="card">
    <p class="muted">承認で確定した成果に否認（取り消し）の通知が来た、または否認した成果に承認の通知が来たものです。ポイント台帳は変えていません。
    GF Rewards に事情を確かめ、ポイントを取り消す・付けるときは会員詳細の「ポイントの手動調整」で行ってから「確認済みにする」を押してください。</p>
</div>
<div class="table-wrap">
    <table>
        <thead><tr><th>ID</th><th>届いた日時</th><th>会員</th><th>案件 / 成果地点</th><th>確定済みの状態</th><th>届いた状態</th><th>通知ポイント</th><th></th></tr></thead>
        <tbody>
        @forelse ($conflicts as $c)
            <tr>
                <td>{{ $c->id }}<div class="muted"><a href="{{ route('admin.postbacks.index', ['cv_id' => $c->cv_id]) }}">{{ $c->cv_id }}</a></div></td>
                <td>{{ $c->conflict_at?->format('Y/n/j H:i') }}</td>
                <td>@if ($c->user)<a href="{{ route('admin.members.show', $c->user) }}">{{ $c->user->display_name ?? $c->user->uid }}</a>@else<span class="muted">{{ $c->external_user_id }}（不明）</span>@endif</td>
                <td>{{ $c->campaign_name }}<div class="muted">{{ $c->external_campaign_id }} / {{ $c->cv_action_id }} {{ $c->cv_action_name }}</div></td>
                <td>{{ \App\Models\Conversion::STATUS_LABELS[$c->status] ?? $c->status }}</td>
                <td><strong>{{ \App\Models\Conversion::STATUS_LABELS[$c->conflict_status] ?? $c->conflict_status }}</strong></td>
                <td class="num">{{ number_format($c->points) }}</td>
                <td>
                    <form method="post" action="{{ route('admin.conversions.resolve-conflict', $c) }}" onsubmit="return confirm('確認済みにします（ポイント台帳は変わりません）。よろしいですか？')">
                        @csrf
                        <button type="submit" class="btn-outline">確認済みにする</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="8" class="muted">確認待ちの成果はありません。</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
