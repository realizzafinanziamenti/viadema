<?php

namespace App\Services\Fides;

use InvalidArgumentException;

final class Decimal
{
    public static function cents(string $value): string
    {
        if (! preg_match('/^\d{1,11}(?:[.,]\d{1,2})?$/D', $value)) {
            throw new InvalidArgumentException('Importo non valido.');
        }
        $parts = explode('.', str_replace(',', '.', $value));

        return ltrim($parts[0].str_pad($parts[1] ?? '', 2, '0'), '0') ?: '0';
    }

    public static function money(string $cents): string
    {
        if (! preg_match('/^-?\d{1,13}$/D', $cents)) {
            throw new FidesException('response');
        }
        $digits = str_pad(ltrim(ltrim($cents, '-'), '0'), 3, '0', STR_PAD_LEFT);

        return (str_starts_with($cents, '-') ? '-' : '').substr($digits, 0, -2).'.'.substr($digits, -2);
    }
}
