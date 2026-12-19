@extends('admin.layouts.app')
@section('title', 'KPI')
@section('content')
@php
    $columns = \App\Services\Kpi\KpiReport::COLUMNS;
    $distinct = \App\Services\Kpi\KpiReport::DISTINCT_COLUMNS;
    $pct = fn (int $part, int $whole) => $whole > 0 ? number_format($part * 100 / $whole, 1).'%' : '-';
    $weekdays = ['日', '月', '火', '水', '木', '金', '土'];
    $total = array_fill_keys(array_keys($columns), 0);
    foreach ($daily as $row) {
        foreach ($columns as $key => $label) {
            $total[$key] += $row[$key];
        }
    }
    $current = $monthly[$month->format('Y-m')];
@endphp
<h1>KPI</h1>

<div class="stats">
    <div><div class="muted">有効な会員</div><strong>{{ number_format($snapshot['members']) }}</strong> 人</div>
    <div><div class="muted">うちメールアドレス確認済み</div><strong>{{ $pct($snapshot['email_verified'], $snapshot['members']) }}</strong> <span class="muted">{{ number_format($snapshot['email_verified']) }} 人</span></div>
    <div><div class="muted">未交換のポイント（確定）</div><strong>{{ number_format($snapshot['points_available']) }}</strong> P</div>
    <div><div class="muted">判定中のポイント</div><strong>{{ number_format($snapshot['points_pending']) }}</strong> P</div>
</div>

<div class="card" style="margin-top:16px">
    <form method="get" action="{{ route('admin.kpi.index') }}" class="inline">
        <div><label for="month">月</label><input id="month" type="month" name="month" value="{{ $month->format('Y-m') }}"></div>
        <div><button type="submit" class="btn-outline">表示</button></div>
        <div><a class="btn" href="{{ route('admin.kpi.export', ['month' => $month->format('Y-m')]) }}">日別の CSV</a></div>
        <div><a class="btn" href="{{ route('admin.kpi.export', ['month' => $month->format('Y-m'), 'type' => 'monthly']) }}">月別の CSV</a></div>
    </form>
    <p class="muted">日付は日本時間で区切ります。デバッグ用の会員は数えません。利用者数はログインした状態でサイトを使った人の数です（2026年12月18日から記録）。成果（発生）は最初の通知が届いた日、承認・否認は判定された日、報酬額は承認された成果の自社への報酬です。付与ポイントは確定したものを、自然付与（成果・紹介・イベント参加）と管理画面からの付与（ポイント調整のプラス分）に分けています。粗利の目安は「報酬額 − 両方の付与ポイント」（1P＝1円）です。換金申請は却下したものを除きます。イベント参加は開催日で数えます。</p>
</div>

<h2>{{ $month->format('Y年n月') }}のまとめ</h2>
<div class="stats" style="margin-bottom:16px">
    <div><div class="muted">新規登録</div><strong>{{ number_format($current['signups']) }}</strong> 人</div>
    <div><div class="muted">月末の会員数</div><strong>{{ number_format($current['members_end']) }}</strong> 人</div>
    <div><div class="muted">利用者数（月）</div><strong>{{ number_format($current['active_users']) }}</strong> 人</div>
    <div><div class="muted">成果（承認）</div><strong>{{ number_format($current['approved']) }}</strong> 件</div>
    <div><div class="muted">報酬額</div><strong>{{ number_format($current['revenue']) }}</strong> 円</div>
    <div><div class="muted">粗利の目安</div><strong>{{ number_format($current['gross_profit']) }}</strong> 円</div>
    <div><div class="muted">登録した人のうちクリックした割合</div><strong>{{ $pct($current['cohort_clicked'], $current['signups']) }}</strong></div>
    <div><div class="muted">登録した人のうち成果が出た割合</div><strong>{{ $pct($current['cohort_converted'], $current['signups']) }}</strong></div>
</div>

<h2>月別（{{ $month->format('Y年n月') }}までの12か月）</h2>
<div class="table-wrap card" style="padding:0"><table>
    <thead><tr>
        <th>月</th>
        @foreach ($columns as $label)<th>{{ $label }}</th>@endforeach
        <th>月末の会員数</th><th>登録→クリック</th><th>登録→成果</th><th>クリック→成果</th>
    </tr></thead>
    <tbody>
    @foreach ($monthly as $ym => $row)
        <tr>
            <td>{{ \Carbon\CarbonImmutable::createFromFormat('Y-m-d', $ym.'-01')->format('Y/n') }}</td>
            @foreach ($columns as $key => $label)<td class="num">{{ number_format($row[$key]) }}</td>@endforeach
            <td class="num">{{ number_format($row['members_end']) }}</td>
            <td class="num">{{ $pct($row['cohort_clicked'], $row['signups']) }}</td>
            <td class="num">{{ $pct($row['cohort_converted'], $row['signups']) }}</td>
            <td class="num">{{ $pct($row['conversions'], $row['clicks']) }}</td>
        </tr>
    @endforeach
    </tbody>
</table></div>
<p class="muted">登録→クリック・登録→成果は、その月に登録した人のうち、今日までに案件をクリックした人・成果（否認を除く）が出た人の割合です。クリック→成果はその月の成果（発生）÷ 案件クリックの件数です。</p>

<h2>日別（{{ $month->format('Y年n月') }}）</h2>
<div class="table-wrap card" style="padding:0"><table>
    <thead><tr>
        <th>日付</th>
        @foreach ($columns as $label)<th>{{ $label }}</th>@endforeach
    </tr></thead>
    <tbody>
    @foreach ($daily as $date => $row)
        @php($d = \Carbon\CarbonImmutable::parse($date))
        <tr>
            <td>{{ $d->format('n/j') }}（{{ $weekdays[$d->dayOfWeek] }}）</td>
            @foreach ($columns as $key => $label)<td class="num">{{ number_format($row[$key]) }}</td>@endforeach
        </tr>
    @endforeach
        <tr>
            <th>合計</th>
            @foreach ($columns as $key => $label)
                <th class="num" style="text-align:right">{{ in_array($key, $distinct, true) ? number_format($current[$key]) : number_format($total[$key]) }}</th>
            @endforeach
        </tr>
    </tbody>
</table></div>
<p class="muted">合計の行の利用者数・クリックした人数は、同じ人を1回だけ数えた月の人数です（日別の足し算ではありません）。</p>
@endsection
