# frontend/ の作業ルール（AI エージェント・開発者共通）

POIFO（ポイフォ）の会員向けサイト。Astro 7 の **静的出力** を S3＋CloudFront で配信する。
API は別ホスト（`https://api.<domain>`、[../backend/](../backend/)）にあり、ブラウザから Cookie 付きで呼ぶ。
画面の仕様は [../docs/specs/screen-spec.md](../docs/specs/screen-spec.md)、機能のルールは [../docs/specs/functional-spec.md](../docs/specs/functional-spec.md)、色は [../docs/brand/README.md](../docs/brand/README.md)。

## 絶対に守ること

- **このリポジトリは public。** 秘密の値を書かない。`PUBLIC_` で始まる環境変数はビルド結果に埋め込まれ誰でも見られるので、URL などの公開してよい値だけにする。API キー類はフロントに置かない（必要ならバックエンドで扱う）。
- **静的サイトのまま保つ。** SSR・アダプター（`output: 'server'`）・サーバ側の処理を入れない。S3 に置けるファイルだけを出力する。
- **変わるデータはビルドに埋め込まない。** 案件・イベント・会員情報・ポイントは、ブラウザから API（`src/lib/api.ts`）で取得して表示する。管理画面での更新を再ビルドなしで反映するため。
- **API から来た文字列は必ずエスケープする。** HTML に入れるときは `escapeHtml()`、URL を属性に入れるときは `safeUrl()`（`src/lib/format.ts`）を通す。`innerHTML` に生の値を入れない。
- **API は `src/lib/api.ts` 経由で呼ぶ。** 直接 `fetch` しない（`credentials: 'include'`・CSRF の扱いをまとめてあるため）。POST などの更新系は `withCsrf()` を通す。
- **案件のリンクは `campaignGoUrl()`（API の `/go/{id}`）を使う。** ASP の計測リンクをフロントで組み立てない（会員IDを付けるのはバックエンドの役目）。
- **ロゴは `public/images/` の書き出し済み画像を使う。** 描き直したり、フォントで似せたりしない。
- **キャラクター（ポイフォックス）は `src/components/Mascot.astro` で `public/images/mascot/` の書き出し済み WebP を使う。** 描き直し・色や形の加工・別ポーズの自作はしない。
- **納品のキービジュアル・バナー・説明画像は `src/components/Visual.astro` で `public/images/visuals/` の書き出し済み WebP を使う。** どの画面にどれを使うかは [../docs/brand/README.md](../docs/brand/README.md) の割り当て表に従う。文字入りの画像は `alt` に画像内の文言を入れる。

## URL と画面

- URL はディレクトリ形式で末尾スラッシュあり（`/campaigns/`）。CloudFront Function が `/campaigns/` → `/campaigns/index.html` に読み替える。
- 詳細ページは ID ごとのファイルを作らず、クエリで受ける（`/campaigns/detail/?id=123`、`/events/detail/?id=123`）。
- ログインが必要なページは `<BaseLayout requireLogin>`。未ログインなら `/login/` へ移動する。会員向け・認証まわりのページは `noindex`。
- ログイン状態での出し分けは `data-show="guest"` / `data-show="member"`（BaseLayout が `/v1/me` を見て body に `data-auth` を付ける）。ページのスクリプトで会員情報が要るときは `whenMe()`（`src/lib/session.ts`）を使い、`/v1/me` を何度も呼ばない。

## デザイン

- スマホ優先。**PC でもスマホ幅（480px）の画面を中央に置き**、1024px 以上では左右の余白にメニュー（`SideNav`）と案内（`SideAside`）を出す（BaseLayout の `.shell`）。画面の中身に PC 専用のレイアウト（`min-width` のメディアクエリ）は作らない。
- 説明・案内のセクションは中央揃えの見出し（`.section__title--center`）、一覧のセクションは左の線の見出し（`.section__title`）にして、全部を左揃えにしない。
- 色は `src/styles/global.css` の CSS 変数だけを使う。ティファニーブルー（`--color-brand`）はアクセントに留め、白文字を載せない。3色目のオレンジ（`--color-accent` 系、キャラクター由来）はポイント数・番号・強調の囲みに使い、文字は `--color-accent-strong` にする。主要 CTA は濃色背景（`.btn`）か LINE の緑（`.btn--line`）。
- スマホでは未ログインのとき、画面下に「LINEで無料で始める」を追従させる（BaseLayout。マイページ・ログイン・`noindex` のページでは出さない。同じボタンがページ内で見えている間は引っ込める）。
- ポイントの状態（判定中・確定・否認）は色だけでなく文字でも示す。
- 文字は M PLUS Rounded 1c（2026-11-27 お試し、`@fontsource/m-plus-rounded-1c` をビルドに同梱。BaseLayout で 400・700・800 を読み込む）。見出し（h1〜h3）とボタンは 800、ほかの太字は 700。読み込んでいない太さ（500・600・900）は使わない。強い影は使わない。
- キャラクターは「ポイ活サイトらしさ」を出すために使う（2026-11-21 yamadaさん）。ただし多すぎると鬱陶しいので、**1画面1体まで**・案件カードなど一覧やカードの中には入れない・置くのは「画面の入口（見出しの横に小さく）」「空」「完了」「エラー」のとき（2026-11-27 yamadaさん）。どの画面のどこに置くかは [../docs/brand/README.md](../docs/brand/README.md)「キャラクターの置き方」に従う。スクリプトで作る空・エラー表示は `emptyState(text, pose)` / `loadError()`（`src/lib/render.ts`）を使う。文章で意味が伝わる場所では `alt=""`（装飾扱い）にする。

## 会員に見せる言葉

画面・メール・お知らせの文言は次の呼び方にそろえる（バックエンドが作る文言も同じ）。呼び方を変えたら、この表と、使っている場所すべてを一緒に直す。

| 使う | 使わない | 決めた日 |
|---|---|---|
| マイページ（`/mypage/`。ボタン・リンクは「マイページを見る」など） | ポイント通帳 | 2026-12-22 先方要望、2026-12-26 yamada さん |
| ポイント履歴（マイページの中の、明細・交換履歴・案件の利用履歴の見出し） | ポイント通帳 | 2026-12-26 yamada さん |
| デジタルギフト®（® を必ず付ける） | デジタルギフト | 2026-12-21 先方のレギュレーション |
| 「500P」（ポイントの単位は P。規約の本文は「ポイント」のまま） | 500ポイント、500pt | 2026-11-28 yamada さん |

## コーディング

- TypeScript（strict）。コメントは日本語で、なぜそうするかを書く。
- 共通部品は `src/components/`、API・整形・描画の関数は `src/lib/`。ページ固有のスタイルはそのページの `<style>` に置く。
- 依存パッケージは必要最小限にする（UI フレームワークは入れていない。入れる前に相談する）。

## 決め事を書き込む

作業の中で決め事（呼び方・仕様・運用・作り方のルール）ができたら、口頭や PR の説明だけで終わらせず、**同じ PR でリポジトリの文書に書き込む**（2026-12-26 yamada さん）。

- 作業のルール・呼び方 → この AGENTS.md（frontend / backend の両方に関わるものは両方から分かるようにする）
- 機能・画面の仕様 → `docs/specs/`、使い方・構成 → README
- 決めた日と決めた人を添える。前の決め事を変えたときは、古い記述が残っていないかリポジトリ全体を検索して一緒に直す
- public リポジトリなので、秘密の値・取引先の社外秘の内容は書かない

## 確認方法

変更したら必ず実行し、通ってからコミットする。

```sh
npm ci
npm run build     # astro check（型チェック）→ astro build。dist/ に出力
```

画面を変えたら、バックエンドをローカルで起動（`../backend/README.md`）してから `npm run dev` で実際に表示を確かめる。
