<?php

namespace App\Services\Exchange;

use App\Services\Withdrawals\WithdrawalException;

/**
 * 交換先1つ分の条件（config/poifo.php の exchange_methods の1件）。
 */
final class ExchangeMethod
{
    public const BANK_TRANSFER = 'bank_transfer';

    /** デジタルギフトで発行する交換先（機能仕様 7.7） */
    public const DG_BANK = 'dg_bank';

    public const DIGITAL_GIFT = 'digital_gift';

    public const DIGITAL_GIFT_CODES = [self::DG_BANK, self::DIGITAL_GIFT];

    public const STATUS_OPEN = 'open';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_HIDDEN = 'hidden';

    public const FEE_NONE = 'none';

    public const FEE_FIXED = 'fixed';

    public const FEE_PERCENT = 'percent';

    /** @param array{type: string, amount_yen?: int, percent?: int|float} $fee */
    public function __construct(
        public readonly string $code,
        public readonly string $name,
        public readonly string $shortName,
        public readonly string $description,
        public readonly ?string $icon,
        public readonly string $status,
        public readonly int $sort,
        public readonly int $minPoints,
        public readonly int $stepPoints,
        public readonly ?int $maxPoints,
        public readonly float $yenPerPoint,
        public readonly array $fee,
        public readonly int $reviewDays,
        public readonly ExchangeMethodHandler $handler,
        public readonly string $category = '',
        public readonly string $deliveryNote = '',
        /** @var list<int>|null 額面（選べるポイント数）。あればこの中からしか申請できない */
        public readonly ?array $denominations = null,
        /** 商標ロゴの画像（URL かサイト内のパス）。あれば一覧・詳細でアイコンの代わりに出す */
        public readonly ?string $logo = null,
    ) {}

    public static function fromConfig(string $code, array $c): self
    {
        $handler = app($c['handler']);

        if (! $handler instanceof ExchangeMethodHandler) {
            throw new \LogicException("交換先 {$code} の handler が ExchangeMethodHandler を実装していません。");
        }

        $status = in_array($c['status'] ?? null, [self::STATUS_OPEN, self::STATUS_SUSPENDED, self::STATUS_HIDDEN], true)
            ? $c['status'] : self::STATUS_HIDDEN;

        $denominations = self::parseDenominations($c['denominations'] ?? null);

        return new self(
            code: $code,
            name: $c['name'],
            shortName: $c['short_name'] ?? $c['name'],
            description: $c['description'] ?? '',
            icon: $c['icon'] ?? null,
            status: $status,
            sort: (int) ($c['sort'] ?? 100),
            // 額面がある交換先は、いちばん小さい額面が最低ポイント
            minPoints: $denominations ? $denominations[0] : max(1, (int) $c['min_points']),
            stepPoints: max(1, (int) ($c['step_points'] ?? 1)),
            maxPoints: isset($c['max_points']) ? (int) $c['max_points'] : null,
            yenPerPoint: (float) $c['yen_per_point'],
            fee: ($c['fee'] ?? null) ?: ['type' => self::FEE_NONE],
            reviewDays: max(0, (int) ($c['review_days'] ?? 0)),
            handler: $handler,
            category: (string) ($c['category'] ?? ''),
            deliveryNote: (string) ($c['delivery_note'] ?? ''),
            denominations: $denominations,
            logo: ($c['logo'] ?? null) ?: null,
        );
    }

    /**
     * @return list<int>|null 「500,1000」のような文字列か配列。小さい順・重複なし。
     *                        「500-10000/500」と書くと、500 から 10000 まで 500 刻みの全部になる（自由入力に見える額面）
     */
    private static function parseDenominations(mixed $value): ?array
    {
        if (is_string($value) && preg_match('/^\s*(\d+)\s*-\s*(\d+)\s*\/\s*(\d+)\s*$/', $value, $m)) {
            [$from, $to, $step] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            $value = $step > 0 && $from <= $to ? range($from, $to, $step) : [];
        } elseif (is_string($value)) {
            $value = explode(',', $value);
        }

        if (! is_array($value)) {
            return null;
        }

        $list = array_values(array_unique(array_filter(array_map(fn ($v) => (int) trim((string) $v), $value), fn (int $v) => $v > 0)));
        sort($list);

        return $list === [] ? null : $list;
    }

    public function isAccepting(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    public function isVisible(): bool
    {
        return $this->status !== self::STATUS_HIDDEN;
    }

    /** 交換額（円未満切り捨て） */
    public function amountYen(int $points): int
    {
        return (int) floor($points * $this->yenPerPoint);
    }

    /** 手数料（交換額を超えない） */
    public function feeYen(int $amountYen): int
    {
        $fee = match ($this->fee['type'] ?? self::FEE_NONE) {
            self::FEE_FIXED => (int) ($this->fee['amount_yen'] ?? 0),
            self::FEE_PERCENT => (int) floor($amountYen * (float) ($this->fee['percent'] ?? 0) / 100),
            default => 0,
        };

        return min(max(0, $fee), $amountYen);
    }

    /**
     * 申請できるポイントの条件（最低・刻み・上限）。残高のチェックは WithdrawalService で行う。
     *
     * @throws WithdrawalException
     */
    public function assertPoints(int $points): void
    {
        if ($this->denominations !== null) {
            if (! in_array($points, $this->denominations, true)) {
                $step = $this->denominationStep();
                throw new WithdrawalException($step !== null
                    ? number_format($this->denominations[0]).'P〜'.number_format($this->denominations[count($this->denominations) - 1]).'P の '.number_format($step).'P 単位で申請してください。'
                    : '選べる額面（'.implode('・', array_map(fn (int $p) => number_format($p).'P', $this->denominations)).'）から選んでください。');
            }

            return;
        }

        if ($points < $this->minPoints) {
            throw new WithdrawalException('換金できるのは '.number_format($this->minPoints).' ポイントからです。');
        }

        if ($this->maxPoints !== null && $points > $this->maxPoints) {
            throw new WithdrawalException('1回に申請できるのは '.number_format($this->maxPoints).' ポイントまでです。');
        }

        if (($points - $this->minPoints) % $this->stepPoints !== 0) {
            throw new WithdrawalException(number_format($this->stepPoints).' ポイント単位で申請してください。');
        }
    }

    /** 額面が等間隔で3つ以上なら、その刻み（会員サイトは金額の入力欄で見せる）。それ以外は null */
    public function denominationStep(): ?int
    {
        $d = $this->denominations;
        if ($d === null || count($d) < 3) {
            return null;
        }

        $step = $d[1] - $d[0];
        for ($i = 2; $i < count($d); $i++) {
            if ($step !== $d[$i] - $d[$i - 1]) {
                return null;
            }
        }

        return $step;
    }

    /**
     * 会員向け API で返す条件
     *
     * @return array{code: string, name: string, description: string, category: string, delivery_note: string, icon: string|null, logo: string|null, denominations: list<int>|null, status: 'open'|'suspended'|'hidden', accepting: bool, min_points: int, step_points: int, max_points: int|null, yen_per_point: float, fee: array{type: 'none'|'fixed'|'percent', amount_yen: int, percent: float}, review_days: int, requires_recipient: bool}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            // 交換先一覧の分け方（現金・ギフト券・電子マネーなど）
            'category' => $this->category,
            // 受け取りまでの目安（例: 月1回まとめて振込）
            'delivery_note' => $this->deliveryNote,
            'icon' => $this->icon,
            // 商標ロゴ（デジタルギフト）。あればアイコンの代わりに出す
            'logo' => $this->logo,
            // 額面。あれば会員はこの中から1つ選んで申請する（ポイント数の入力欄は出さない）
            'denominations' => $this->denominations,
            'status' => (string) $this->status,
            'accepting' => $this->isAccepting(),
            'min_points' => (int) $this->minPoints,
            'step_points' => (int) $this->stepPoints,
            'max_points' => $this->maxPoints,
            'yen_per_point' => $this->yenPerPoint,
            'fee' => [
                'type' => $this->fee['type'] ?? self::FEE_NONE,
                'amount_yen' => (int) ($this->fee['amount_yen'] ?? 0),
                'percent' => (float) ($this->fee['percent'] ?? 0),
            ],
            'review_days' => (int) $this->reviewDays,
            'requires_recipient' => $this->handler->requiresRecipient(),
        ];
    }
}
