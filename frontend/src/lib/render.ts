// API のデータからカードの HTML を作る（ブラウザ側で使う）。値は必ず escapeHtml / safeUrl を通す
import type { CampaignSummary, EventSummary, NewsSummary, NoticeSummary } from './api';
import { favoriteButton } from './favorite';
import { escapeHtml, formatDate, formatDateTime, formatMonthDay, formatPoints, formatTime, safeUrl } from './format';
import { mascotImg, type MascotPose } from './mascot';

/** 定率の案件の表示（購入額の◯%。機能仕様 5.4） */
export function formatRate(rate: number): string {
  return `購入額の${Number(rate.toFixed(1))}%`;
}

/**
 * 案件のポイントの表示（「最大」の付け方はここだけで決める。判定は API の points_is_max）。
 * 「最大」は打ち消しの意味があるので、数字より小さくしても読める大きさにする（.points-max、数字の半分くらい）。
 */
export function campaignPointsHtml(c: Pick<CampaignSummary, 'points' | 'points_is_max' | 'points_rate'>): string {
  if (c.points == null) return c.points_rate != null ? escapeHtml(formatRate(c.points_rate)) : 'ポイントは詳細へ';
  return `${c.points_is_max ? '<span class="points-max">最大</span>' : ''}${escapeHtml(formatPoints(c.points))}`;
}

/**
 * 案件の行（トップの案件一覧。2026-11-29 の見本 brand/redesign/components/campaign-list-rows.png）。
 * アイコン｜案件名と灰色の小さいカテゴリ｜右に大きいポイントと ＞。お気に入りの☆は付けない（2026-11-29 yamada さん）。
 * categoryLabel は管理画面で決めたカテゴリの表示名（なければ ASP のカテゴリ名のまま）。
 */
export function campaignRow(c: CampaignSummary, categoryLabel?: (name: string) => string): string {
  const icon = safeUrl(c.icon_url);
  const category = c.category ? (categoryLabel?.(c.category) ?? c.category) : '';
  return `
    <li>
      <a class="campaign-row" href="/campaigns/detail/?id=${c.id}">
        ${icon ? `<img class="campaign-row__icon" src="${escapeHtml(icon)}" alt="" loading="lazy" width="64" height="64">` : '<span class="campaign-row__icon campaign-row__icon--none" aria-hidden="true"></span>'}
        <span class="campaign-row__body">
          <span class="campaign-row__name">${escapeHtml(c.name)}</span>
          ${category ? `<span class="campaign-row__meta">${escapeHtml(category)}</span>` : ''}
        </span>
        <span class="campaign-row__points${c.points == null && c.points_rate == null ? ' campaign-row__points--none' : ''}">${campaignPointsHtml(c)}</span>
      </a>
    </li>`;
}

/**
 * 案件カード。リンクの中にボタンを入れられないので、カードの中でリンクとお気に入りボタンを横に並べる。
 * ended（お気に入り一覧で掲載が終わった案件）は薄く出し、案件詳細へのリンクにしない。
 */
export function campaignCard(c: CampaignSummary, options: { ended?: boolean } = {}): string {
  const icon = safeUrl(c.icon_url);
  const inner = `
      ${icon ? `<img src="${escapeHtml(icon)}" alt="" loading="lazy" width="64" height="64">` : '<span class="campaign-card__noicon" aria-hidden="true"></span>'}
      <span class="campaign-card__body">
        <span class="campaign-card__name">${escapeHtml(c.name)}</span>
        ${c.category ? `<span class="campaign-card__meta">${escapeHtml(c.category)}</span>` : ''}
        ${options.ended ? '<span class="badge badge--muted campaign-card__ended">掲載終了</span>' : `<span class="campaign-card__points">${campaignPointsHtml(c)}</span>`}
      </span>`;
  return `
    <div class="card campaign-card${options.ended ? ' campaign-card--ended' : ''}">
      ${options.ended ? `<span class="campaign-card__link">${inner}</span>` : `<a class="campaign-card__link" href="/campaigns/detail/?id=${c.id}">${inner}</a>`}
      ${favoriteButton(c.id, c.is_favorite)}
    </div>`;
}

const PLATFORM_LABEL: Record<string, string> = { ios: 'iPhone', android: 'Android', pc: 'PC' };

/**
 * 案件の詳しいカード（案件一覧の「詳しく表示」。2026-12-20 yamada さん「詳しく表示のわりに中身が見られない」）。
 * アイコン｜案件名（3行まで）・ポイント・カテゴリと対応端末｜☆。その下に成果地点ごとの行（名前とポイント、3件まで）と、
 * 判定までの日数・掲載終了日。案件詳細を開かなくても「何をすると何P」が分かるようにする。
 */
export function campaignDetailCard(c: CampaignSummary, categoryLabel?: (name: string) => string): string {
  const icon = safeUrl(c.icon_url);
  const category = c.category ? (categoryLabel?.(c.category) ?? c.category) : '';
  const platforms = c.user_platforms.map((p) => PLATFORM_LABEL[p]).filter(Boolean);
  const actions = c.actions.filter((a) => a.name);
  const shown = actions.slice(0, 3);
  const days = actions.map((a) => a.approve_days).filter((d): d is number => d != null);
  const minDays = days.length ? Math.min(...days) : null;
  const maxDays = days.length ? Math.max(...days) : null;
  const facts = [
    minDays != null ? `判定まで約${minDays === maxDays ? minDays : `${minDays}〜${maxDays}`}日` : '',
    c.ends_at ? `${formatMonthDay(c.ends_at)}まで` : '',
  ].filter(Boolean);
  return `
    <div class="card campaign-dcard">
      <a class="campaign-dcard__link" href="/campaigns/detail/?id=${c.id}">
        <span class="campaign-dcard__head">
          ${icon ? `<img class="campaign-dcard__icon" src="${escapeHtml(icon)}" alt="" loading="lazy" width="72" height="72">` : '<span class="campaign-dcard__icon campaign-dcard__icon--none" aria-hidden="true"></span>'}
          <span class="campaign-dcard__body">
            <span class="campaign-dcard__name">${escapeHtml(c.name)}</span>
            <span class="campaign-dcard__points${c.points == null ? ' campaign-dcard__points--none' : ''}">${campaignPointsHtml(c)}</span>
            ${category || platforms.length ? `<span class="campaign-dcard__meta">${escapeHtml(category)}${platforms.length ? `<span class="campaign-dcard__platforms">${platforms.map((p) => `<span>${escapeHtml(p)}</span>`).join('')}</span>` : ''}</span>` : ''}
          </span>
        </span>
        ${shown.length ? `<span class="campaign-dcard__actions">${shown
          .map((a) => `<span class="campaign-dcard__action"><span>${escapeHtml(a.name ?? '')}</span><strong>${a.points != null ? escapeHtml(formatPoints(a.points)) : '条件をご確認ください'}</strong></span>`)
          .join('')}${actions.length > shown.length ? `<span class="campaign-dcard__more">ほか${actions.length - shown.length}件の獲得条件</span>` : ''}</span>` : ''}
        ${facts.length ? `<span class="campaign-dcard__facts">${escapeHtml(facts.join('・'))}</span>` : ''}
      </a>
      ${favoriteButton(c.id, c.is_favorite)}
    </div>`;
}

/**
 * 案件のタイル（3列で並べる表示。2026-12-20 先方要望、参考は大手ポイントサイトの「スペシャルセレクト」の並び）。
 * 正方形の画像・案件名（2行まで）・ポイント。favorite を付けると画像の右上にお気に入りの☆を重ねる
 * （案件一覧では付ける。トップは案件の行と同じく付けない）。リンクの中にボタンを入れられないので、☆はリンクの外に重ねる。
 */
export function campaignTile(c: CampaignSummary, options: { favorite?: boolean } = {}): string {
  const icon = safeUrl(c.icon_url);
  return `
    <li class="campaign-tile">
      <a class="campaign-tile__link" href="/campaigns/detail/?id=${c.id}">
        ${icon ? `<img class="campaign-tile__img" src="${escapeHtml(icon)}" alt="" loading="lazy" width="120" height="120">` : '<span class="campaign-tile__img campaign-tile__img--none" aria-hidden="true"></span>'}
        <span class="campaign-tile__name">${escapeHtml(c.name)}</span>
        <span class="campaign-tile__points${c.points == null ? ' campaign-tile__points--none' : ''}">${campaignPointsHtml(c)}</span>
      </a>
      ${options.favorite ? favoriteButton(c.id, c.is_favorite) : ''}
    </li>`;
}

/**
 * 空・見つからない・読み込めないときの表示。pose を渡すとキャラクターを上に添える。
 * キャラクターは1画面1体まで（docs/brand/README.md「キャラクターの置き方」）なので、
 * すでにキャラクターがいる画面（トップ・イベント一覧など）では pose を渡さない。
 * tag は入れる先に合わせる（<ul> の中なら 'li'）。
 */
export function emptyState(text: string, pose?: MascotPose, tag: 'p' | 'li' | 'div' = 'p'): string {
  if (!pose) return `<${tag} class="empty">${escapeHtml(text)}</${tag}>`;
  const box = tag === 'p' ? 'div' : tag;
  return `<${box} class="empty empty--mascot">${mascotImg(pose)}<span class="empty__text">${escapeHtml(text)}</span></${box}>`;
}

/** 「読み込めませんでした」の共通表示（謝るポイフォックス付き） */
export const loadError = (text = '読み込めませんでした。時間をおいて再度お試しください。', tag: 'p' | 'li' | 'div' = 'p') =>
  emptyState(text, 'sorry', tag);

/** お知らせ一覧の1行（日付・タイトル・重要の印） */
export const newsRow = (n: NewsSummary) => `
  <li>
    <a class="news-row" href="/news/detail/?id=${n.id}">
      <span class="news-row__date">${n.published_at ? escapeHtml(formatDate(n.published_at)) : ''}${n.is_important ? '<span class="badge badge--important">重要</span>' : ''}</span>
      <span class="news-row__title">${escapeHtml(n.title)}</span>
    </a>
  </li>`;

/** 自分宛てのお知らせの1行（日付・新着の印・タイトル） */
export const noticeRow = (n: NoticeSummary) => `
  <li>
    <a class="news-row" href="/news/detail/?notice=${n.id}">
      <span class="news-row__date">${escapeHtml(formatDate(n.created_at))}${n.is_unread ? '<span class="badge badge--important">新着</span>' : ''}</span>
      <span class="news-row__title">${escapeHtml(n.title)}</span>
    </a>
  </li>`;

// イベント一覧（S04）の行で使う線のアイコン（見本 brand/redesign/events/ に寄せた緑の線）
const lineIcon = (body: string, cls: string) =>
  `<svg class="${cls}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${body}</svg>`;
const EVENT_ICON = {
  calendar: lineIcon('<rect x="3.5" y="5" width="17" height="15.5" rx="2.5"/><path d="M3.5 10h17M8 3v4M16 3v4"/>', 'event-row__icon'),
  online: lineIcon('<rect x="4" y="5" width="16" height="11" rx="1.5"/><path d="M2 19h20"/>', 'event-row__icon'),
  // 丸に P（参加ポイントの行）
  points: lineIcon('<circle cx="12" cy="12" r="9"/><path d="M10 16.5v-9h2.8a2.6 2.6 0 0 1 0 5.2H10"/>', 'event-row__icon'),
  place: lineIcon('<path d="M12 21s-6.5-6-6.5-11a6.5 6.5 0 0 1 13 0c0 5-6.5 11-6.5 11z"/><circle cx="12" cy="10" r="2.3"/>', 'event-row__icon'),
  // サムネイルがないイベントの絵（見本の2枚目と同じ吹き出し2つ）
  noThumb: lineIcon(
    '<path d="M3 9.5C3 7 5.2 5 8 5h1c2.8 0 5 2 5 4.5S11.8 14 9 14H7.5L4.5 16.5l.7-3.1C3.9 12.6 3 11.1 3 9.5z"/><path d="M10.5 15.6c.6 1.6 2.3 2.9 4.5 2.9h1.5l3 2.5-.7-3.1c1.3-.8 2.2-2.3 2.2-3.9 0-2.2-1.7-4-4-4.4"/><path d="M6.5 9.5h.01M8.5 9.5h.01M10.5 9.5h.01"/>',
    'event-row__nothumb',
  ),
};

/**
 * イベント一覧（S04）の開催予定の1件（第2版、2026-11-29 の見本 brand/redesign/events/mockup-events-mobile-v2.png）。
 * 日時・タイトル、右上に小さいサムネイル（ないときは吹き出しの絵）、開催方法の行、P マーク付きの参加ポイント・残り枠の行、
 * 横いっぱいの「詳しく見る」。トップのイベントカード（eventCard）とは別の形。
 */
export function eventRow(e: EventSummary): string {
  const thumb = safeUrl(e.thumbnail_url);
  const online = (e.format ?? '').includes('オンライン');
  const extras = [
    e.reward_points > 0 ? `参加で${formatPoints(e.reward_points)}` : '',
    e.accepting && e.remaining_seats !== null ? (e.remaining_seats === 0 ? '満員' : `残り${e.remaining_seats}人`) : '',
  ].filter(Boolean);
  return `
    <a class="event-row" href="/events/detail/?id=${e.id}">
      <span class="event-row__head">
        <span class="event-row__lead">
          <span class="event-row__date">${EVENT_ICON.calendar}${escapeHtml(formatDateTime(e.starts_at))}</span>
          <span class="event-row__title">${escapeHtml(e.title)}</span>
        </span>
        <span class="event-row__thumb">${thumb ? `<img src="${escapeHtml(thumb)}" alt="" loading="lazy" width="72" height="72">` : EVENT_ICON.noThumb}</span>
      </span>
      ${e.format ? `<span class="event-row__line">${online ? EVENT_ICON.online : EVENT_ICON.place}${escapeHtml(e.format)}</span>` : ''}
      ${extras.length ? `<span class="event-row__line">${EVENT_ICON.points}${escapeHtml(extras.join('・'))}</span>` : ''}
      <span class="event-row__more">詳しく見る</span>
    </a>`;
}

/** 終了したイベントの1件。日時・タイトル・「終了」のチップ・＞ だけの小さい行（第2版の見本） */
export function eventEndedRow(e: EventSummary): string {
  return `
    <a class="event-ended" href="/events/detail/?id=${e.id}">
      <span class="event-ended__body">
        <span class="event-row__date">${EVENT_ICON.calendar}${escapeHtml(formatDateTime(e.starts_at))}</span>
        <span class="event-ended__title">${escapeHtml(e.title)}</span>
      </span>
      <span class="event-ended__chip">終了</span>
    </a>`;
}

/** 「11/30(月) 23:00〜23:30」。終了が別の日なら終了側にも日付を付ける。終了がなければ開始だけ */
function eventTimeRange(e: Pick<EventSummary, 'starts_at' | 'ends_at'>): string {
  const start = `${formatMonthDay(e.starts_at)} ${formatTime(e.starts_at)}`;
  if (!e.ends_at) return start;
  const sameDay = formatMonthDay(e.ends_at) === formatMonthDay(e.starts_at);
  return `${start}〜${sameDay ? '' : `${formatMonthDay(e.ends_at)} `}${formatTime(e.ends_at)}`;
}

/**
 * トップの「みんなでポイ活！」のイベントカード（トップ第2版の見本 brand/redesign/mockup/top-mobile-v2-events-crop.png）。
 * 左にサムネイル（ないときは吹き出しの絵）、右に開催方法のチップ・日時（開始〜終了）・タイトル・参加特典・「詳しく見る」。
 * 参加ポイントが 0 のイベントは参加特典の行を出さない。
 */
export function eventCard(e: EventSummary): string {
  const thumb = safeUrl(e.thumbnail_url);
  return `
    <a class="event-card" href="/events/detail/?id=${e.id}">
      <span class="event-card__thumb">${thumb ? `<img src="${escapeHtml(thumb)}" alt="" loading="lazy" width="120" height="120">` : EVENT_ICON.noThumb}</span>
      <span class="event-card__body">
        ${e.format ? `<span class="event-card__chip">${escapeHtml(e.format)}</span>` : ''}
        <span class="event-card__date">${escapeHtml(eventTimeRange(e))}</span>
        <span class="event-card__title">${escapeHtml(e.title)}</span>
        ${e.reward_points > 0 ? `<span class="event-card__reward">参加特典<strong>${escapeHtml(formatPoints(e.reward_points))}</strong></span>` : ''}
        <span class="event-card__more">詳しく見る</span>
      </span>
    </a>`;
}
