// お問い合わせの種類と、種類ごとに追加で聞く項目（機能仕様 11.2）。
// バックエンドの App\Services\Contact\ContactService::CATEGORIES と同じ定義。変えたら両方を直す

export type ContactField = {
  key: string;
  label: string;
  required: boolean;
  type: 'text' | 'date' | 'number' | 'select';
  options?: [string, string][];
  placeholder?: string;
  maxlength?: number;
};

export type ContactCategory = {
  code: string;
  label: string;
  /** ログインしないと送れない（会員の記録を調べる種類） */
  login: boolean;
  fields: ContactField[];
};

export const CONTACT_CATEGORIES: ContactCategory[] = [
  {
    code: 'points',
    label: 'ポイント・成果について',
    login: true,
    fields: [
      { key: 'campaign', label: '案件名', required: true, type: 'text', maxlength: 100, placeholder: '案件ページの名前' },
      { key: 'used_on', label: '利用した日', required: true, type: 'date' },
      {
        key: 'situation',
        label: '状況',
        required: true,
        type: 'select',
        options: [
          ['not_credited', 'ポイントが反映されない'],
          ['pending', '判定中のまま変わらない'],
          ['rejected', '否認された'],
        ],
      },
    ],
  },
  {
    code: 'exchange',
    label: 'ポイント交換（換金）について',
    login: true,
    fields: [
      { key: 'requested_on', label: '申請日', required: true, type: 'date' },
      { key: 'requested_points', label: '申請したポイント', required: false, type: 'number' },
    ],
  },
  {
    code: 'referral',
    label: '友達紹介について',
    login: true,
    fields: [{ key: 'friend_joined', label: '紹介した友達が登録したおおよその時期', required: false, type: 'text', maxlength: 50, placeholder: '例：11月の中ごろ' }],
  },
  {
    code: 'account',
    label: 'アカウント・ログインについて',
    login: false,
    fields: [
      {
        key: 'symptom',
        label: '症状',
        required: true,
        type: 'select',
        options: [
          ['cannot_login', 'ログインできない'],
          ['lost_line', '機種変更などで LINE を引き継げなかった'],
          ['other', 'その他'],
        ],
      },
      { key: 'line_name', label: 'LINE の表示名', required: false, type: 'text', maxlength: 50 },
    ],
  },
  {
    code: 'privacy',
    label: '個人情報の取扱い（開示等の請求）',
    login: false,
    fields: [
      {
        key: 'request_type',
        label: '請求の内容',
        required: true,
        type: 'select',
        options: [
          ['disclosure', '開示'],
          ['correction', '訂正・追加・削除'],
          ['suspension', '利用停止・消去・第三者提供の停止'],
          ['other', 'その他'],
        ],
      },
      {
        key: 'is_member',
        label: '会員かどうか',
        required: true,
        type: 'select',
        options: [
          ['member', '会員'],
          ['former', '退会した'],
          ['non_member', '会員ではない'],
        ],
      },
    ],
  },
  { code: 'other', label: 'その他', login: false, fields: [] },
];
