<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title', '管理画面') | POIFO 管理画面</title>
    <style>
        :root { --brand: #3AD1CE; --brand-bg: #E9F9F9; --text: #1A1E21; --muted: #5F6B70; --border: #E3E9EA; --danger: #C4353A; --warn-bg: #FFF4DB; }
        * { box-sizing: border-box; }
        body { font-family: "Noto Sans JP", "Hiragino Kaku Gothic ProN", Meiryo, sans-serif; color: var(--text); margin: 0; background: #F7FAFA; line-height: 1.6; }
        header { background: var(--text); color: #fff; }
        header .inner { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; min-height: 52px; gap: 16px; padding: 0 16px; }
        header a { color: #fff; text-decoration: none; }
        header .brand { font-weight: 700; border-left: 4px solid var(--brand); padding-left: 8px; }
        header .account { display: flex; align-items: center; gap: 16px; }
        header .account form { margin: 0; }
        .layout { display: flex; align-items: flex-start; }
        .sidebar { flex: 0 0 200px; position: sticky; top: 0; max-height: 100vh; overflow-y: auto; background: #fff; border-right: 1px solid var(--border); min-height: calc(100vh - 52px); padding: 12px 0 24px; font-size: .92rem; }
        .sidebar .group { margin-top: 12px; padding: 0 16px 4px; color: var(--muted); font-size: .78rem; font-weight: 600; }
        .sidebar a { display: block; padding: 6px 16px; color: var(--text); text-decoration: none; border-left: 3px solid transparent; }
        .sidebar a:hover { background: var(--brand-bg); }
        .sidebar a.active { background: var(--brand-bg); border-left-color: var(--brand); font-weight: 600; }
        main { flex: 1; min-width: 0; max-width: 1200px; margin: 0 auto; padding: 24px 24px 48px; }
        h1 { font-size: 1.3rem; font-weight: 600; margin: 0 0 16px; }
        .card { background: #fff; border: 1px solid var(--border); border-radius: 10px; padding: 16px; margin-bottom: 16px; }
        .narrow { max-width: 420px; margin: 48px auto; }
        label { display: block; font-weight: 600; margin: 12px 0 4px; }
        input[type=text], input[type=email], input[type=password], input[type=month], input[type=date], input[type=datetime-local], input[type=number], input[type=url], textarea, select { width: 100%; padding: 8px 10px; border: 1px solid var(--border); border-radius: 6px; font-size: 1rem; }
        .inline { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; }
        .inline > div { min-width: 160px; }
        button, .btn { display: inline-block; padding: 8px 16px; border-radius: 6px; border: 1px solid var(--text); background: var(--text); color: #fff; font-size: .95rem; cursor: pointer; text-decoration: none; }
        .btn-outline { background: #fff; color: var(--text); }
        .btn-danger { background: var(--danger); border-color: var(--danger); }
        button:disabled { opacity: .45; cursor: not-allowed; }
        .flash { background: var(--brand-bg); border: 1px solid var(--brand); padding: 10px 14px; border-radius: 8px; margin-bottom: 16px; }
        .errors { background: #FDECEC; border: 1px solid var(--danger); color: var(--danger); padding: 10px 14px; border-radius: 8px; margin-bottom: 16px; }
        .errors ul { margin: 0; padding-left: 1.2em; }
        table { width: 100%; border-collapse: collapse; background: #fff; font-size: .9rem; }
        th, td { border-bottom: 1px solid var(--border); padding: 8px; text-align: left; vertical-align: top; }
        th { background: var(--brand-bg); white-space: nowrap; }
        td.num { text-align: right; white-space: nowrap; }
        tr.warn td { background: var(--warn-bg); }
        .muted { color: var(--muted); font-size: .85rem; }
        .badge { display: inline-block; padding: 0 8px; border-radius: 999px; background: var(--border); font-size: .8rem; white-space: nowrap; }
        .badge-requested { background: #FFF4DB; } .badge-approved { background: var(--brand-bg); } .badge-paid { background: #E6F4EA; } .badge-rejected { background: #FDECEC; }
        .table-wrap { overflow-x: auto; }
        .qr svg { width: 200px; height: 200px; }
        textarea { min-height: 120px; font-family: inherit; }
        .grid2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 0 16px; }
        .stats { display: flex; flex-wrap: wrap; gap: 16px; }
        .stats > div { background: #fff; border: 1px solid var(--border); border-radius: 10px; padding: 12px 16px; min-width: 160px; }
        .stats strong { font-size: 1.3rem; }
        .pager { margin: 12px 0; }
        .pager nav { display: flex; gap: 8px; flex-wrap: wrap; }
        h2 { font-size: 1.05rem; margin: 0 0 8px; }
        pre { background: #fff; border: 1px solid var(--border); padding: 12px; border-radius: 8px; overflow-x: auto; font-size: .85rem; }
        code { background: var(--brand-bg); padding: 2px 6px; border-radius: 4px; word-break: break-all; }
        .menu-toggle { display: none; background: transparent; border: 1px solid #fff; padding: 4px 10px; font-size: .9rem; }
        .sidebar-backdrop { display: none; }
        /* スマホ・狭い画面（768px 以下）: 左メニューはしまっておき、「メニュー」ボタンで左から出す。表は横にスクロール */
        @media (max-width: 768px) {
            header .inner { padding: 0 12px; gap: 8px; min-height: 48px; flex-wrap: nowrap; }
            header .brand .full { display: none; }
            header .brand { font-size: .95rem; }
            header .account { gap: 10px; font-size: .85rem; }
            header .account .me { display: none; }
            header .account button { padding: 4px 10px; font-size: .85rem; }
            .menu-toggle { display: inline-block; }
            .sidebar { position: fixed; top: 0; left: 0; bottom: 0; z-index: 30; width: 240px; max-height: none; min-height: 0; transform: translateX(-100%); transition: transform .2s; box-shadow: 2px 0 12px rgba(0,0,0,.15); }
            body.menu-open .sidebar { transform: none; }
            body.menu-open .sidebar-backdrop { display: block; position: fixed; inset: 0; z-index: 20; background: rgba(0,0,0,.35); }
            main { padding: 16px 12px 40px; }
            .card { padding: 12px; }
            .narrow { margin: 24px auto; }
            .inline > div { min-width: 0; flex: 1 1 140px; }
            .grid2 { grid-template-columns: 1fr; }
            .stats > div { min-width: 0; flex: 1 1 140px; }
            table { display: block; overflow-x: auto; -webkit-overflow-scrolling: touch; }
            th, td { padding: 6px; }
            th { white-space: nowrap; }
            td { min-width: 6em; }
            td.num, td:has(> input[type=checkbox]:only-child) { min-width: 0; }
            td:has(> form.inline) { min-width: 20em; }
            .inline label:has(> input[type=checkbox]) { white-space: nowrap; }
            h1 { font-size: 1.15rem; }
            input, select, textarea { font-size: 16px; }
        }
    </style>
</head>
<body>
@auth('admin')
@php
    $me = auth('admin')->user();
    // 左のサイドメニュー（管理ユーザ関連以外の画面）。[見出し => [[表示名, ルート名, 現在地の判定]]]。画面仕様 4章
    $menu = [
        '' => [
            ['ホーム', 'admin.home', 'admin.home'],
            ['KPI', 'admin.kpi.index', 'admin.kpi.*'],
        ],
        '換金・成果' => [
            ['換金申請', 'admin.withdrawals.index', 'admin.withdrawals.*'],
            ['成果通知の受信ログ', 'admin.postbacks.index', 'admin.postbacks.*'],
            ['保留した成果', 'admin.conversions.held', 'admin.conversions.*'],
        ],
        '会員' => [
            ['会員', 'admin.members.index', 'admin.members.*'],
            ['紹介報酬', 'admin.referrals.rewards', 'admin.referrals.rewards'],
            ['紹介の設定', 'admin.referrals.settings', 'admin.referrals.settings*'],
        ],
        '掲載' => [
            ['案件', 'admin.campaigns.index', 'admin.campaigns.*'],
            ['カテゴリ', 'admin.campaign-categories.index', 'admin.campaign-categories.*'],
            ['イベント', 'admin.events.index', 'admin.events.*'],
            ['お知らせ', 'admin.news.index', 'admin.news.*'],
            ['個別お知らせ', 'admin.member-notices.index', 'admin.member-notices.*'],
        ],
        '運用' => [
            ['メンテナンス予定', 'admin.maintenance.edit', 'admin.maintenance.*'],
        ],
        '資料' => [
            ['仕様 wiki', 'admin.wiki.index', 'admin.wiki.*'],
        ],
    ];
@endphp
<header>
    <div class="inner">
        <div style="display:flex;align-items:center;gap:10px">
            <button type="button" class="menu-toggle" aria-controls="admin-sidebar" aria-expanded="false">メニュー</button>
            <a class="brand" href="{{ route('admin.home') }}">POIFO<span class="full"> 管理画面</span></a>
        </div>
        <div class="account">
            @if ($me->isOwner())
                <a href="{{ route('admin.admins.index') }}">管理ユーザ</a>
            @endif
            <span class="me" style="color:#ccc">{{ $me->name }}（{{ $me->roleLabel() }}）</span>
            <form method="post" action="{{ route('admin.logout') }}">
                @csrf
                <button type="submit" class="btn-outline">ログアウト</button>
            </form>
        </div>
    </div>
</header>
<div class="layout">
<div class="sidebar-backdrop"></div>
<nav class="sidebar" id="admin-sidebar" aria-label="メニュー">
    @foreach ($menu as $group => $items)
        @if ($group !== '')<div class="group">{{ $group }}</div>@endif
        @foreach ($items as [$label, $route, $pattern])
            <a href="{{ route($route) }}" @class(['active' => request()->routeIs($pattern)])>{{ $label }}</a>
        @endforeach
    @endforeach
    <div class="group">開発</div>
    <a href="{{ route('admin.api-docs.ui') }}" target="_blank" rel="noopener">API 仕様書</a>
</nav>
@endauth
<main>
    @if (session('status'))
        <div class="flash">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="errors"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @yield('content')
</main>
@auth('admin')
</div>
<script>
    // スマホ幅で左メニューを開け閉めする（PC では常に表示）
    (function () {
        var button = document.querySelector('.menu-toggle');
        var backdrop = document.querySelector('.sidebar-backdrop');
        function set(open) {
            document.body.classList.toggle('menu-open', open);
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        button.addEventListener('click', function () { set(!document.body.classList.contains('menu-open')); });
        backdrop.addEventListener('click', function () { set(false); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { set(false); } });
    })();
</script>
@endauth
</body>
</html>
