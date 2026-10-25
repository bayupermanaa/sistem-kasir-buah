<?php

namespace App\Support;

final class MoneyInput
{
    public static function normalize(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return $value;
        }

        $text = preg_replace('/^\s*Rp\s*/i', '', trim((string) $value));
        $text = str_replace([' ', "\u{00A0}"], '', $text);

        if (preg_match('/^\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?$/', $text)) {
            return str_replace(',', '.', str_replace('.', '', $text));
        }

        if (preg_match('/^\d+[\.,]\d{1,2}$/', $text)) {
            return str_replace(',', '.', $text);
        }

        return preg_replace('/\D/', '', $text);
    }
}
