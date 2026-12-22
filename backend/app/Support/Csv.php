<?php

namespace App\Support;

/**
 * 管理画面から出す CSV の共通処理。
 */
final class Csv
{
    /**
     * 数式インジェクション対策。氏名・案件名などは会員や外部の入力値なので、Excel で開いたときに
     * 数式として実行されないよう、先頭が = + - @ タブ CR の文字列には ' を付ける。
     */
    public static function cell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
