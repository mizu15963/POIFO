@extends('admin.layouts.app')
@section('title', $campaign->exists ? '案件の編集' : '案件の登録')
@section('content')
<h1>{{ $campaign->exists ? '案件の編集' : '案件の登録' }}</h1>
<form method="post" action="{{ $campaign->exists ? route('admin.campaigns.update-content', $campaign) : route('admin.campaigns.store') }}" class="card">
    @csrf
    @if ($campaign->exists) @method('put') @endif
    <div class="grid2">
        <div>
            <label for="provider">ASP（必須）</label>
            @if ($campaign->exists)
                <input id="provider" type="text" value="{{ $providers[$campaign->provider]['name'] ?? $campaign->provider }}（ID {{ $campaign->id }}）" disabled>
            @else
                <select id="provider" name="provider">
                    @foreach ($providers as $code => $p)
                        <option value="{{ $code }}" @selected(old('provider', $data['provider']) === $code)>{{ $p['name'] }}（インセンティブ率 {{ rtrim(rtrim(number_format($p['incentive_rate'], 2), '0'), '.') }}%）</option>
                    @endforeach
                </select>
            @endif
        </div>
        <div>
            <label for="external_id">広告ID（AD.TRACK・afb は必須。AD.TRACK は計測リンクの _article の値、afb は成果通知の adid の値。自社は空でよい）</label>
            <input id="external_id" type="text" name="external_id" maxlength="64" value="{{ old('external_id', $data['external_id']) }}">
        </div>
    </div>
    <label for="click_url">計測リンク（必須。AD.TRACK・afb は ASP のリンクをそのまま貼る。afb は管理画面の広告原稿の href の URL。会員の ID などは遷移のときに自動で付けます）</label>
    <input id="click_url" type="url" name="click_url" maxlength="2048" required value="{{ old('click_url', $data['click_url']) }}">
    <label for="name">案件名（必須）</label>
    <input id="name" type="text" name="name" maxlength="255" required value="{{ old('name', $data['name']) }}">
    <label for="description">説明</label>
    <textarea id="description" name="description" maxlength="5000">{{ old('description', $data['description']) }}</textarea>
    <label for="conversion_condition">成果条件・注意事項</label>
    <textarea id="conversion_condition" name="conversion_condition" maxlength="5000">{{ old('conversion_condition', $data['conversion_condition']) }}</textarea>
    <div class="grid2">
        <div>
            <label for="category">カテゴリ（必須）</label>
            <select id="category" name="category" required>
                <option value=""></option>
                @foreach ($categories as $category)
                    <option value="{{ $category }}" @selected(old('category', $data['category']) === $category)>{{ $category }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="platform">対象端末</label>
            <select id="platform" name="platform">
                <option value="">すべて</option>
                @foreach (\App\Services\Campaigns\ManualCampaigns::PLATFORMS as $platform)
                    <option value="{{ $platform }}" @selected(old('platform', $data['platform']) === $platform)>{{ $platform }}</option>
                @endforeach
            </select>
        </div>
    </div>
    <label for="icon_url">アイコン画像の URL</label>
    <input id="icon_url" type="url" name="icon_url" maxlength="1024" value="{{ old('icon_url', $data['icon_url']) }}">
    <div class="grid2">
        <div>
            <label for="revenue_type">報酬の種類（必須）</label>
            <select id="revenue_type" name="revenue_type">
                @foreach (\App\Services\Campaigns\ManualCampaigns::REVENUE_TYPES as $value => $label)
                    <option value="{{ $value }}" @selected(old('revenue_type', $data['revenue_type']) === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="reward">報酬額（必須。税抜。定額は円、定率は %。自社案件は会員に付けるポイント）</label>
            <input id="reward" type="text" name="reward" inputmode="decimal" required value="{{ old('reward', $data['reward']) }}">
        </div>
        <div>
            <label for="incentive_rate">インセンティブ率（%。空なら ASP 共通の率）</label>
            <input id="incentive_rate" type="text" name="incentive_rate" inputmode="decimal" value="{{ old('incentive_rate', $data['incentive_rate']) }}" placeholder="例: 70">
        </div>
        <div>
            <label for="auto_reward">自動付与（自社の定額の案件だけ）</label>
            <select id="auto_reward" name="auto_reward">
                <option value="">なし</option>
                @foreach (\App\Services\Campaigns\OwnCampaignRewards::TRIGGERS as $value => $label)
                    <option value="{{ $value }}" @selected(old('auto_reward', $data['auto_reward']) === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="external_status">掲載状態</label>
            <select id="external_status" name="external_status">
                @foreach (\App\Services\Campaigns\ManualCampaigns::STATUSES as $value => $label)
                    <option value="{{ $value }}" @selected(old('external_status', $data['external_status']) === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="starts_at">掲載開始（空なら今から）</label>
            <input id="starts_at" type="datetime-local" name="starts_at" value="{{ old('starts_at', $data['starts_at'] ? str_replace(' ', 'T', $data['starts_at']) : '') }}">
        </div>
        <div>
            <label for="ends_at">掲載終了（空なら期限なし）</label>
            <input id="ends_at" type="datetime-local" name="ends_at" value="{{ old('ends_at', $data['ends_at'] ? str_replace(' ', 'T', $data['ends_at']) : '') }}">
        </div>
    </div>
    @if (! $campaign->exists)
        <label style="font-weight:400"><input type="checkbox" name="is_invite_only" value="1" @checked(old('is_invite_only'))> 招待URL限定にする（サイトの一覧に出さず、発行した招待URLからだけ見られる）</label>
    @endif
    @if ($campaign->exists)
        <p class="muted">会員に見せているポイント: {{ $campaign->max_points !== null ? number_format($campaign->max_points).'P' : '購入額の'.(\App\Http\Controllers\Api\CampaignController::pointsRate($campaign->conversion_actions ?? []) ?? 0).'%' }}（報酬額 × インセンティブ率で計算します）</p>
    @else
        <p class="muted">会員に見せるポイントは「報酬額 × インセンティブ率」で計算します（1P 未満は切り捨て）。報酬額は会員には見せません。</p>
    @endif
    <p class="muted">自動付与を「メールアドレスの確認」にすると、この案件が掲載中の間だけ、メールアドレスをはじめて確認した会員に自動でポイントが付きます（1人1回）。停止・非表示・招待URL限定・期間外の間は付きません。計測リンクには登録情報のページ（{{ config('poifo.front_url') }}/mypage/account/）を入れてください。</p>
    <p class="muted">削除はできません。止めるときは掲載状態を「停止」にしてください。非表示・招待URL限定・おすすめ・特集の印・並び順は案件一覧で変えます。</p>
    <p><button type="submit">保存</button> <a class="btn btn-outline" href="{{ route('admin.campaigns.index') }}">戻る</a></p>
</form>
@endsection
