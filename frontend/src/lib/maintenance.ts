// メンテナンスの予定（API /v1/maintenance。機能仕様 9.5）。管理画面 A25 で登録する。
// 全ページ上部のお知らせバー（MaintenanceBar）、案件詳細の一時停止、メンテナンス画面の終了予定時刻に使う。
import { API_BASE_URL } from './config';

export type MaintenanceSchedule = {
  starts_at: string;
  ends_at: string;
  /** この時刻から案件への移動（/go/）を止める */
  campaigns_stop_at: string;
  /** いま案件への移動を止めているか */
  campaigns_stopped: boolean;
};

let cached: Promise<MaintenanceSchedule | null> | null = null;

/** 今の予定。なければ・読めなければ null（ページの表示を止めないよう、失敗しても投げない）。1ページで1回だけ読む */
export function fetchMaintenance(): Promise<MaintenanceSchedule | null> {
  cached ??= fetch(`${API_BASE_URL}/v1/maintenance`, { headers: { Accept: 'application/json' } })
    .then((res) => (res.ok ? res.json() : { data: null }))
    .then((body: { data: MaintenanceSchedule | null }) => body.data ?? null)
    .catch(() => null);
  return cached;
}

const day = new Intl.DateTimeFormat('ja-JP', { timeZone: 'Asia/Tokyo', month: 'numeric', day: 'numeric', weekday: 'short' });
const time = new Intl.DateTimeFormat('ja-JP', { timeZone: 'Asia/Tokyo', hour: 'numeric', minute: '2-digit' });

/** 12月21日(月) 2:00 */
export function formatMaintenanceTime(iso: string): string {
  const d = new Date(iso);
  return `${day.format(d)} ${time.format(d)}`;
}

/** 12月21日(月) 2:00〜5:00（日をまたぐときは終わりにも日付を付ける） */
export function formatMaintenancePeriod(s: MaintenanceSchedule): string {
  const start = new Date(s.starts_at);
  const end = new Date(s.ends_at);
  const endText = day.format(start) === day.format(end) ? time.format(end) : formatMaintenanceTime(s.ends_at);
  return `${formatMaintenanceTime(s.starts_at)}〜${endText}`;
}
