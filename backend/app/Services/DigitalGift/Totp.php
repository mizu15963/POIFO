<?php

namespace App\Services\DigitalGift;

use InvalidArgumentException;

/**
 * デジタルギフト API のアクセストークン（RFC 6238 の TOTP）。
 * 先方の指定は SHA256・15秒・8桁で、前後のずれは許容されない（サーバの時刻合わせが必須）。
 */
class Totp
{
    /**
     * @param  string  $secret  共通鍵。$encoding が base32 なら Base32 文字列、raw ならその文字列をそのまま鍵にする
     */
    public static function generate(
        string $secret,
        ?int $time = null,
        int $step = 15,
        int $digits = 8,
        string $algorithm = 'sha256',
        string $encoding = 'base32',
    ): string {
        $key = $encoding === 'raw' ? $secret : self::base32Decode($secret);
        $counter = intdiv($time ?? time(), $step);

        $hash = hash_hmac($algorithm, pack('J', $counter), $key, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $code = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($code % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    public static function base32Decode(string $value): string
    {
        $value = strtoupper(preg_replace('/[\s=-]/', '', $value));
        if ($value === '' || ! preg_match('/^[A-Z2-7]+$/', $value)) {
            throw new InvalidArgumentException('共通鍵が Base32 の形式ではありません（DIGITAL_GIFT_SECRET_ENCODING=raw を試してください）。');
        }

        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($value) as $char) {
            $bits .= str_pad(decbin(strpos($alphabet, $char)), 5, '0', STR_PAD_LEFT);
        }

        $bytes = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $bytes .= chr(bindec($byte));
            }
        }

        return $bytes;
    }
}
