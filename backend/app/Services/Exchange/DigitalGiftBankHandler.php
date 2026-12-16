<?php

namespace App\Services\Exchange;

/** 銀行振込（デジタルギフトの受取先 allbank だけを入れた購入IDで発行する） */
class DigitalGiftBankHandler extends DigitalGiftHandler
{
    public function code(): string
    {
        return ExchangeMethod::DG_BANK;
    }
}
