// バックエンド API（api.<domain>）をブラウザから呼ぶ。
// サイトは静的なので、会員情報・案件・イベントなど変わるデータはすべてブラウザで取得する。
// ログインは Cookie（セッション）で、別オリジンなので credentials: 'include' が必須。
import { API_BASE_URL } from './config';

export type Points = { available: number; pending: number };

export type Me = {
  /** 会員ID（問い合わせのときに伝えてもらう） */
  uid: string;
  display_name: string | null;
  avatar_url: string | null;
  registered_at: string | null;
  points: Points;
  /** ポイントの有効期限の日（YYYY-MM-DD。最後に確定ポイントを獲得した日から180日。利用可能ポイントが0なら null） */
  points_expire_on: string | null;
  /** いまの版の利用規約に同意しているか。false なら初回登録（/welcome/）で同意してもらう */
  terms_agreed: boolean;
  /** 全員向けのお知らせの未読の数。ヘッダーのバッジは unread_notice_count との合計 */
  unread_news_count: number;
  /** 自分宛ての個別のお知らせの未読の数 */
  unread_notice_count: number;
  line_friend_url: string | null;
} & EmailState;

/** メールアドレスの状態（機能仕様 3.5。連絡用で、ログインには使わない） */
export type EmailState = {
  /** 確認済みのアドレス */
  email: string | null;
  email_verified: boolean;
  /** 確認待ちのアドレス（確認済みから変えている途中もここ） */
  pending_email: string | null;
  /** false なら未登録。初回登録（/welcome/）へ案内し、案件に進ませない */
  email_registered: boolean;
  email_marketing_opt_in: boolean;
  /** 成果のお知らせメール（判定中・確定・否認）を受け取るか。既定はオン */
  email_conversion_notice: boolean;
};

export type CampaignSummary = {
  id: number;
  name: string;
  category: string | null;
  platform: string | null;
  icon_url: string | null;
  points: number | null;
  /** points の前に「最大」を付けるか（成果地点が2つ以上・定率を含む案件だけ true。1つで額が決まる案件に付けると有利誤認のおそれ） */
  points_is_max: boolean;
  /** 管理画面で登録した定率の案件の、会員に付く率（購入額の◯%）。points がある案件・それ以外は null */
  points_rate: number | null;
  is_featured: boolean;
  ends_at: string | null;
  /** 対応端末（ios / android / pc）。案件一覧の「詳しく表示」で出す */
  user_platforms: string[];
  /** 成果地点（名前・定額のポイント・判定までの日数）。定率の地点は points が null */
  actions: { name: string | null; points: number | null; approve_days: number | null }[];
  /** ログイン中ならお気に入り登録済みか（未ログインは常に false） */
  is_favorite: boolean;
};

export type FavoriteItem = CampaignSummary & {
  /** 掲載中か（掲載が終わった・非表示の案件は false。「掲載終了」と出して詳細へ進ませない） */
  listed: boolean;
  favorited_at: string | null;
};

export type NewsSummary = { id: number; title: string; is_important: boolean; published_at: string | null };
export type NewsDetail = NewsSummary & { body: string };
/** 自分宛ての個別のお知らせ（機能仕様 11.1.1）。kind は行き先のリンクを決めるのに使う（src/lib/notice.ts） */
export type NoticeSummary = { id: number; kind: string; title: string; is_unread: boolean; created_at: string };
export type NoticeDetail = NoticeSummary & { body: string };

export type ClickItem = {
  id: number;
  campaign_id: number;
  campaign_name: string | null;
  icon_url: string | null;
  listed: boolean;
  /** 招待URLからだけ見られる案件で、まだ利用できるか（listed は false になる） */
  invite_only: boolean;
  clicked_at: string;
};

export type ExchangeMethod = {
  code: string;
  name: string;
  description: string;
  /** 交換先一覧の分け方（現金・ギフト券など） */
  category: string;
  /** 受け取りまでの目安 */
  delivery_note: string;
  icon: string | null;
  /** 商標ロゴ（デジタルギフト）。あればアイコンの代わりに出す */
  logo: string | null;
  /** 額面（ポイント数）。あればこの中から1つ選んで申請する（入力欄は出さない） */
  denominations: number[] | null;
  status: 'open' | 'suspended' | 'hidden';
  accepting: boolean;
  min_points: number;
  step_points: number;
  max_points: number | null;
  yen_per_point: number;
  fee: { type: 'none' | 'fixed' | 'percent'; amount_yen: number; percent: number };
  review_days: number;
  requires_recipient: boolean;
};

export type CampaignDetail = Omit<CampaignSummary, 'actions'> & {
  /** サイト内で達成すると自動でポイントが付く自社案件の種類（機能仕様 4.10）。ふつうの案件は null */
  auto_reward: 'email_verification' | null;
  /** 招待URLからだけ見られる案件か（機能仕様 4.11） */
  is_invite_only: boolean;
  /** ログイン中の会員がもう達成していて、ポイントが付かないか */
  is_completed: boolean;
  description: string | null;
  conversion_condition: string | null;
  actions: { name: string | null; description: string | null; points: number | null; points_rate: number | null; approve_days: number | null }[];
};

export type EventSummary = {
  id: number;
  title: string;
  summary: string | null;
  starts_at: string;
  ends_at: string | null;
  format: string | null;
  thumbnail_url: string | null;
  status: 'published' | 'ended';
  /** 参加上限人数（なければ上限なし） */
  capacity: number | null;
  /** 残りの枠（上限なしは null） */
  remaining_seats: number | null;
  /** 参加を確認した会員に付与するポイント */
  reward_points: number;
  /** 参加を受け付けているか（公開中で開始前） */
  accepting: boolean;
};

export type EventDetail = EventSummary & {
  body: string | null;
  notes: string | null;
  /** ログイン中の会員の参加状況（未参加・未ログインは null） */
  participation: 'joined' | 'cancelled' | 'attended' | 'absent' | null;
  /** 担当（空なら null） */
  staff_name: string | null;
  /** 参加URL（Zoom・Google Meet）。参加した会員にだけ、開催当日（join_url_opens_at）から返る */
  join_url: string | null;
  /** 参加URLを見せ始める時刻（開始日の0時、日本時間） */
  join_url_opens_at: string;
  /** 参加認証コード（数字6桁）。参加予定の本人にだけ、申し込んだ直後から返る。ミーティングのチャットに送ってもらう */
  attendance_code: string | null;
};

/** name は ASP のカテゴリ名（絞り込みに使う）、label はメニューのボタンに出す表示名、in_menu はメニューに出すか（管理画面 A18） */
export type CampaignCategory = { name: string; label: string; count: number; in_menu: boolean };

export type PointHistoryItem = {
  id: number;
  type: string;
  type_label: string;
  status: 'pending' | 'confirmed' | 'rejected';
  points: number;
  description: string | null;
  created_at: string;
  confirmed_at: string | null;
};

type Paged<T> = { data: T[]; meta: { current_page: number; last_page: number } };

export type WithdrawalItem = {
  id: number;
  exchange_method: string;
  exchange_method_name: string | null;
  points: number;
  amount_yen: number;
  status: 'requested' | 'approved' | 'rejected' | 'paid';
  created_at: string;
  paid_at: string | null;
  /** デジタルギフトの受け取り用URLと有効期限（発行済みのものだけ） */
  gift: { url: string; expires_at: string | null } | null;
};

export type WithdrawalList = {
  data: WithdrawalItem[];
  meta: {
    available_points: number;
  };
};

export class ApiError extends Error {
  constructor(
    public status: number,
    /** 入力エラー（422）のときの項目ごとのメッセージ */
    public errors: Record<string, string[]> = {},
  ) {
    super(`API error: ${status}`);
  }
}

/** メンテナンス画面へ移る。戻り先として今のパスを ?back= に付ける（メンテナンス画面にいるときは何もしない） */
function goMaintenance() {
  if (location.pathname.startsWith('/maintenance/')) return;
  const back = location.pathname + location.search;
  location.assign(`/maintenance/?back=${encodeURIComponent(back)}`);
}

async function request<T>(path: string, init: RequestInit = {}): Promise<T> {
  const res = await fetch(`${API_BASE_URL}${path}`, {
    ...init,
    credentials: 'include',
    headers: { Accept: 'application/json', ...(init.headers || {}) },
  });
  if (res.status === 503) {
    // バックエンドがメンテナンス中（php artisan down）。どの画面からでもメンテナンス画面へ移す
    goMaintenance();
  }
  if (!res.ok) {
    const body = res.status === 422 ? await res.json().catch(() => ({})) : {};
    throw new ApiError(res.status, body.errors ?? {});
  }
  return res.json() as Promise<T>;
}

/** POST などの前に CSRF トークンの Cookie（XSRF-TOKEN）を受け取り、ヘッダーに載せる */
async function withCsrf(init: RequestInit): Promise<RequestInit> {
  await fetch(`${API_BASE_URL}/sanctum/csrf-cookie`, { credentials: 'include' });
  const token = document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1];
  return { ...init, headers: { ...(init.headers || {}), 'X-XSRF-TOKEN': token ? decodeURIComponent(token) : '' } };
}

/** ログインしていなければ null */
export async function fetchMe(): Promise<Me | null> {
  try {
    return (await request<{ data: Me }>('/v1/me')).data;
  } catch (e) {
    if (e instanceof ApiError && e.status === 401) return null;
    throw e;
  }
}

/** tag: 特集の印（はじめて向け・ゲーム案件特集・みんなで挑戦中）、sort: 'points' でポイントの多い順（高還元） */
export const fetchCampaigns = (
  params: { featured?: boolean; perPage?: number; page?: number; category?: string; tag?: string; sort?: 'points' } = {},
) => {
  const q = new URLSearchParams();
  if (params.featured) q.set('featured', '1');
  if (params.category) q.set('category', params.category);
  if (params.tag) q.set('tag', params.tag);
  if (params.sort) q.set('sort', params.sort);
  if (params.perPage) q.set('per_page', String(params.perPage));
  if (params.page) q.set('page', String(params.page));
  return request<Paged<CampaignSummary>>(`/v1/campaigns?${q}`);
};

/** invite: 招待URLのトークン。招待URL限定の案件は、これがないと 404（機能仕様 4.11） */
export const fetchCampaign = async (id: string, invite: string | null = null) =>
  (await request<{ data: CampaignDetail }>(`/v1/campaigns/${encodeURIComponent(id)}${invite ? `?invite=${encodeURIComponent(invite)}` : ''}`)).data;

export const fetchEvents = async (params: { upcoming?: boolean; limit?: number } = {}) => {
  const q = new URLSearchParams();
  if (params.upcoming) q.set('upcoming', '1');
  if (params.limit) q.set('limit', String(params.limit));
  return (await request<{ data: EventSummary[] }>(`/v1/events?${q}`)).data;
};

export const fetchCampaignCategories = async () => (await request<{ data: CampaignCategory[] }>('/v1/campaign-categories')).data;

export const fetchEvent = async (id: string) => (await request<{ data: EventDetail }>(`/v1/events/${encodeURIComponent(id)}`)).data;

/** イベントに参加する（満員・開始後などは 422 で errors.event にメッセージ） */
export async function joinEvent(id: string): Promise<EventDetail> {
  return (await request<{ data: EventDetail }>(`/v1/events/${encodeURIComponent(id)}/participation`, await withCsrf({ method: 'POST' }))).data;
}

/** イベントの参加を取り消す（開始前だけ） */
export async function cancelEvent(id: string): Promise<EventDetail> {
  return (await request<{ data: EventDetail }>(`/v1/events/${encodeURIComponent(id)}/participation`, await withCsrf({ method: 'DELETE' }))).data;
}

export const fetchPointHistory = (page = 1) => request<Paged<PointHistoryItem>>(`/v1/me/points?page=${page}`);

export const fetchWithdrawals = () => request<WithdrawalList>('/v1/me/withdrawals');

/** 交換を申請する（method は交換先コード） */
export async function requestWithdrawal(points: number, method: string): Promise<{ id: number }> {
  const init = await withCsrf({ method: 'POST', body: JSON.stringify({ points, method }), headers: { 'Content-Type': 'application/json' } });
  return (await request<{ data: { id: number } }>('/v1/me/withdrawals', init)).data;
}

/** メールアドレスを登録・変更して確認メールを送る（422 なら errors.email にメッセージ） */
export async function registerEmail(email: string, marketingOptIn?: boolean): Promise<EmailState> {
  const body: Record<string, unknown> = { email };
  if (marketingOptIn !== undefined) body.marketing_opt_in = marketingOptIn;
  const init = await withCsrf({ method: 'POST', body: JSON.stringify(body), headers: { 'Content-Type': 'application/json' } });
  return (await request<{ data: EmailState }>('/v1/me/email', init)).data;
}

/** 確認メールを送り直す（1時間3回まで） */
/** 利用規約・プライバシーポリシーに同意する（初回登録 S27 の必須のチェック） */
export async function agreeTerms(): Promise<void> {
  const init = await withCsrf({ method: 'POST', body: JSON.stringify({ agree: true }), headers: { 'Content-Type': 'application/json' } });
  await request('/v1/me/terms', init);
}

export type ContactInput = {
  name: string;
  email: string;
  category: string;
  body: string;
  /** よくある質問・注意事項を確認した */
  confirm_help: boolean;
  agree: boolean;
  /** 画面に見えない欄（ボット対策）。人が送るときは空 */
  website: string;
  /** 種類ごとの項目（src/lib/contact.ts） */
  [field: string]: string | number | boolean | null;
};

/** お問い合わせを送る（ログインしていなくても送れる） */
export async function sendContact(input: ContactInput): Promise<void> {
  const init = await withCsrf({ method: 'POST', body: JSON.stringify(input), headers: { 'Content-Type': 'application/json' } });
  await request('/v1/contact', init);
}

export async function resendEmailVerification(): Promise<EmailState> {
  return (await request<{ data: EmailState }>('/v1/me/email/resend', await withCsrf({ method: 'POST' }))).data;
}

/** メールの受け取りの設定。渡した項目だけ変える */
export async function saveEmailSettings(settings: { marketing_opt_in?: boolean; conversion_notice?: boolean }): Promise<EmailState> {
  const init = await withCsrf({ method: 'PUT', body: JSON.stringify(settings), headers: { 'Content-Type': 'application/json' } });
  return (await request<{ data: EmailState }>('/v1/me/email/settings', init)).data;
}

/** 確認メールのリンクのトークンで確認する（ログインしていなくてよい。422 なら errors.token にメッセージ） */
/** 確認できたら、メール登録の案件で付いたポイントを返す（付かなければ 0。機能仕様 4.10） */
export async function verifyEmail(token: string): Promise<number> {
  const init = await withCsrf({ method: 'POST', body: JSON.stringify({ token }), headers: { 'Content-Type': 'application/json' } });
  const res = await request<{ data: { points_awarded: number } }>('/v1/email/verify', init);
  return res.data.points_awarded;
}

export async function logout(): Promise<void> {
  await request('/v1/logout', await withCsrf({ method: 'POST' }));
}

/** 退会する（手続き中の換金申請があると 422 で errors.leave にメッセージ） */
export async function leave(): Promise<void> {
  const init = await withCsrf({ method: 'POST', body: JSON.stringify({ agree: true }), headers: { 'Content-Type': 'application/json' } });
  await request('/v1/me/leave', init);
}

export const fetchExchangeMethods = async () => (await request<{ data: ExchangeMethod[] }>('/v1/exchange-methods')).data;

/** 案件の利用履歴（「この案件に進む」を押した記録。直近90日） */
export const fetchClicks = (page = 1) => request<Paged<ClickItem>>(`/v1/me/clicks?page=${page}`);

export const fetchFavorites = (page = 1) =>
  request<{ data: FavoriteItem[]; meta: { current_page: number; last_page: number; total: number; limit: number } }>(`/v1/me/favorites?page=${page}`);

/** お気に入りに登録・解除する（上限を超えると 422 で errors.favorite にメッセージ） */
export async function setFavorite(campaignId: number, on: boolean): Promise<void> {
  await request(`/v1/me/favorites/${campaignId}`, await withCsrf({ method: on ? 'PUT' : 'DELETE' }));
}

export const fetchNews = (params: { page?: number; important?: boolean; perPage?: number } = {}) => {
  const q = new URLSearchParams();
  if (params.page) q.set('page', String(params.page));
  if (params.important) q.set('important', '1');
  if (params.perPage) q.set('per_page', String(params.perPage));
  return request<Paged<NewsSummary>>(`/v1/news?${q}`);
};

export const fetchNewsDetail = async (id: string) => (await request<{ data: NewsDetail }>(`/v1/news/${encodeURIComponent(id)}`)).data;

/** お知らせ一覧を開いたことを記録する（未読の数を0にする） */
export async function markNewsSeen(): Promise<void> {
  await request('/v1/me/news/seen', await withCsrf({ method: 'POST' }));
}

export const fetchNotices = (page = 1) => request<Paged<NoticeSummary>>(`/v1/me/notices?page=${page}`);

export const fetchNoticeDetail = async (id: string) => (await request<{ data: NoticeDetail }>(`/v1/me/notices/${encodeURIComponent(id)}`)).data;

/** 自分宛てのお知らせを、一覧で見えていた一番新しいもの（upToId）まで既読にする。残りの未読の数を返す */
export async function markNoticesSeen(upToId: number): Promise<number> {
  const init = await withCsrf({ method: 'POST', body: JSON.stringify({ up_to_id: upToId }), headers: { 'Content-Type': 'application/json' } });
  return (await request<{ data: { unread_notice_count: number } }>('/v1/me/notices/seen', init)).data.unread_notice_count;
}

export type ReferralInfo = {
  code: string;
  url: string;
  /** 運営が紹介を無効にしている（紹介報酬は付かない） */
  disabled: boolean;
  rank: { code: string; name: string; rate: number; is_partner: boolean };
  next_rank: { name: string; rate: number; min_valid_referrals: number; remaining: number } | null;
  summary: { total: number; valid: number; this_month: number; confirmed_this_month: number; pending: number };
  /** 一般のランク（必要な人数の少ない順）のあとに特別パートナー（min_valid_referrals と rate は null。率は会員ごと） */
  ranks: { code: string; name: string; rate: number | null; min_valid_referrals: number | null }[];
  /** 一般のランクの率の範囲（特別パートナーは含まない）。画面には最小値だけ出す */
  rate_range: { min: number; max: number };
  initial_bonus: { points: number; threshold_points: number; days: number };
};

export type ReferralRewardItem = {
  id: number;
  type: 'referral' | 'referral_initial';
  type_label: string;
  status: 'pending' | 'confirmed' | 'rejected';
  points: number;
  created_at: string;
  confirmed_at: string | null;
};

/** 友達紹介（紹介コードがなければこのとき発行される） */
export const fetchReferral = async () => (await request<{ data: ReferralInfo }>('/v1/me/referral')).data;

export const fetchReferralRewards = (page = 1) => request<Paged<ReferralRewardItem>>(`/v1/me/referral/rewards?page=${page}`);

/** 紹介URLのコードが使えるか（紹介した人の名前などは返らない） */
export const checkReferralCode = async (code: string) =>
  (await request<{ data: { valid: boolean } }>(`/v1/referral/codes/${encodeURIComponent(code)}`)).data.valid;
