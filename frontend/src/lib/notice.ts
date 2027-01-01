/** 自分宛てのお知らせの種類ごとの行き先（機能仕様 11.1.1）。載っていない種類（運営からの連絡など）はリンクを出さない */
export const NOTICE_LINKS: Record<string, { href: string; label: string }> = {
  points_adjusted: { href: '/mypage/', label: 'マイページを見る' },
  conversion: { href: '/mypage/', label: 'マイページを見る' },
  event_reward: { href: '/mypage/', label: 'マイページを見る' },
  campaign_reward: { href: '/mypage/', label: 'マイページを見る' },
  points_expired: { href: '/mypage/', label: 'マイページを見る' },
  referral_reward: { href: '/mypage/referral/', label: '友達紹介を見る' },
  rank_up: { href: '/mypage/referral/', label: '友達紹介を見る' },
  gift_issued: { href: '/mypage/?tab=exchanges', label: '交換履歴を見る' },
  withdrawal_rejected: { href: '/mypage/?tab=exchanges', label: '交換履歴を見る' },
};
