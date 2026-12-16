<?php

namespace App\Services\Exchange;

/** デジタルギフト（Amazon・PayPay などの受取先から会員が選ぶ） */
class DigitalGiftGiftHandler extends DigitalGiftHandler
{
    public function code(): string
    {
        return ExchangeMethod::DIGITAL_GIFT;
    }
}
