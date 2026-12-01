// 規約類（利用規約・プライバシーポリシー・運営者情報）の共通設定。
// 本文は src/content/legal/*.md（2026-12-01 先方から受領。文言は変えない）。

/**
 * 制定日（＝リリース日。2026-12-01 yamada さん）。本文に直書きせず、ビルド時の設定（PUBLIC_LEGAL_EFFECTIVE_DATE、例 2027-01-15）から入れる。
 * 未設定のうちは「リリース日に設定」と出す（公開前のベーシック認証の間だけ見える）
 */
const RAW_DATE = (import.meta.env.PUBLIC_LEGAL_EFFECTIVE_DATE || '').trim();

function formatJaDate(iso: string): string | null {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso);
  if (!m) return null;
  return `${Number(m[1])}年${Number(m[2])}月${Number(m[3])}日`;
}

export const LEGAL_EFFECTIVE_DATE = formatJaDate(RAW_DATE) ?? '（リリース日に設定）';

/** Markdown を HTML にしたものの日付の差し込み口を埋める */
export function fillLegal(html: string): string {
  return html.replaceAll('{{EFFECTIVE_DATE}}', LEGAL_EFFECTIVE_DATE);
}
