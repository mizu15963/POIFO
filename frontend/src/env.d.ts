interface ImportMetaEnv {
  readonly PUBLIC_SITE_URL?: string;
  readonly PUBLIC_API_BASE_URL?: string;
  readonly PUBLIC_LINE_OFFICIAL_URL?: string;
  // 規約類の制定日（リリース日。例 2027-01-15）
  readonly PUBLIC_LEGAL_EFFECTIVE_DATE?: string;
}

interface ImportMeta {
  readonly env: ImportMetaEnv;
}
