<?php

namespace App\Services\Exchange;

use App\Models\User;
use App\Services\Withdrawals\WithdrawalException;

/**
 * デジタルギフトで発行する交換先（機能仕様 7.7）。会員の受け取り情報は要らない（口座などはギフトの画面で会員が入れる）。
 * 申請の控えには申請時点の購入IDを残す（あとで購入IDを作り直しても、承認済みの申請は申請時のもので発行する）。
 * 承認後の発行は App\Services\DigitalGift\GiftIssuer（キューのジョブから）。
 */
abstract class DigitalGiftHandler implements ExchangeMethodHandler
{
    /** 交換先コード（config/poifo.php の exchange_methods のキー） */
    abstract public function code(): string;

    public function requiresRecipient(): bool
    {
        return false;
    }

    public function hasRecipient(User $user): bool
    {
        return true;
    }

    public function recipientSnapshot(User $user): array
    {
        $purchaseId = (string) config('poifo.exchange_methods.'.$this->code().'.purchase_id');

        if ($purchaseId === '') {
            throw new WithdrawalException('この交換先は準備中です。', 'method');
        }

        return ['purchase_id' => $purchaseId];
    }
}
