// ビルド時の公開設定。値は .env（PUBLIC_*）から入る
export const API_BASE_URL = (import.meta.env.PUBLIC_API_BASE_URL || 'http://api.localhost:8000').replace(/\/$/, '');
export const LINE_OFFICIAL_URL = import.meta.env.PUBLIC_LINE_OFFICIAL_URL || '';

/** LINE ログイン（会員登録も兼ねる）の入口。API 側でセッションを作ってからサイトに戻ってくる */
export const LINE_LOGIN_URL = `${API_BASE_URL}/auth/line/redirect`;

/** 案件への遷移。API が計測リンクに会員IDを付けてリダイレクトする。invite は招待URL限定の案件のトークン（機能仕様 4.11） */
export const campaignGoUrl = (id: number, invite: string | null = null) =>
  `${API_BASE_URL}/go/${id}${invite ? `?invite=${encodeURIComponent(invite)}` : ''}`;

/**
 * プレオープン中か（2026-12-12 yamada さん）。true の間は、全ページ上のオレンジのお知らせバー・トップのプレオープン案内・
 * 案件が少ないときの「順次追加中」の文言・よくある質問とガイドのプレオープンの項目を出す。
 * 正式オープンのときは false にしてデプロイするだけで消える（ほかの場所は直さなくてよい）。
 */
export const PRE_OPEN = true;

/** 掲載中の案件がこの件数より少ない間は「案件が少ない」とみなし、トップの案件メニュー（未ログイン）を隠す */
export const FEW_CAMPAIGNS = 10;
