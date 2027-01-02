// 招待URL限定の案件（機能仕様 4.11）。招待URLは案件詳細に ?invite=<トークン> を付けたもの。
// LINE ログインから戻ると元のページが分からなくなり、一覧にも出ない案件なので見失う。
// 未ログインで招待URLを開いたら、その URL をしばらくブラウザに覚えておき、ログインのあとに戻す。
import { safeBackPath } from './email';

const KEY = 'poifo_campaign_invite';
const HOURS = 1;

export const campaignInvitePath = (id: number, token: string) => `/campaigns/detail/?id=${id}&invite=${encodeURIComponent(token)}`;

export function saveCampaignInvite(path: string): void {
  try {
    localStorage.setItem(KEY, JSON.stringify({ path, expires: Date.now() + HOURS * 3600_000 }));
  } catch {
    // 保存できない（プライベートモードなど）ときは、招待URLをもう一度開いてもらう
  }
}

/** 覚えている招待URL（なければ null） */
export function loadCampaignInvite(): string | null {
  try {
    const saved = JSON.parse(localStorage.getItem(KEY) ?? 'null') as { path?: string; expires?: number } | null;
    if (!saved?.path || !saved.expires || saved.expires < Date.now()) {
      localStorage.removeItem(KEY);
      return null;
    }
    return safeBackPath(saved.path);
  } catch {
    return null;
  }
}

export function clearCampaignInvite(): void {
  try {
    localStorage.removeItem(KEY);
  } catch {
    // 何もしない
  }
}
