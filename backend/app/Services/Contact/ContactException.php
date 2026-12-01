<?php

namespace App\Services\Contact;

use RuntimeException;

/** お問い合わせを送れないとき。メッセージはそのまま画面に出してよい文面にする */
class ContactException extends RuntimeException
{
    public function __construct(string $message, public readonly string $field = 'form')
    {
        parent::__construct($message);
    }
}
