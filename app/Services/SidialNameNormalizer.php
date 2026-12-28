<?php

namespace App\Services;

final class SidialNameNormalizer
{
    private const PARTICLES = [
        'di', 'de', 'del', 'della', 'dello', 'dei', 'degli', 'delle', 'dell',
        'da', 'dal', 'dalla', 'dalle', 'dai', 'dall', 'd',
        'lo', 'la', 'li', 'le', 'van', 'von',
    ];

    // An unknown pair could include the second half of a double surname.
    private const COMPOUND_NAMES = [
        'anna maria', 'maria rosaria', 'mario luca', 'maria grazia', 'maria luisa',
        'maria teresa', 'maria antonietta', 'maria cristina', 'gian luca', 'gian marco',
    ];

    /** @return array{first_name: string, last_name: string}|null */
    public static function normalize(?string $name, ?string $surname, ?string $currentFirst = null, ?string $currentLast = null): ?array
    {
        $name = self::clean($name);
        $surname = self::clean($surname);
        if ($name === null || $surname === null) {
            return null;
        }
        if ($name !== '' && $surname !== '') {
            foreach ([$name, $surname] as $field) {
                if (! preg_match('/\p{L}/u', $field) || preg_match('/[\p{N}\p{Cc}]/u', $field)) {
                    return null;
                }
            }

            return ['first_name' => $name, 'last_name' => $surname];
        }

        $full = $surname !== '' ? $surname : $name;
        // A known single field may be a partial update, e.g. the surname Rossi Bianchi.
        if (self::sameField($full, $currentFirst) || self::sameField($full, $currentLast)) {
            return null;
        }
        if (! preg_match("/^\p{L}[\p{L}\p{M}]*(?:[ '’‑-]\p{L}[\p{L}\p{M}]*)*$/uD", $full)
            || in_array(mb_strtolower($full), self::COMPOUND_NAMES, true)) {
            return null;
        }

        $parts = explode(' ', $full);
        $boundary = in_array(mb_strtolower($parts[0]), self::PARTICLES, true) ? 2 : 1;
        if (! isset($parts[$boundary])) {
            return null;
        }

        foreach ([$parts[$boundary - 1], $parts[$boundary]] as $word) {
            if (preg_match_all('/\p{L}/u', $word) < 2 || in_array(mb_strtolower($word), self::PARTICLES, true)) {
                return null;
            }
        }

        $first = implode(' ', array_slice($parts, $boundary));
        if (count($parts) > $boundary + 1 && ! in_array(mb_strtolower($first), self::COMPOUND_NAMES, true)) {
            return null;
        }

        return ['first_name' => $first, 'last_name' => implode(' ', array_slice($parts, 0, $boundary))];
    }

    public static function sameField(string $value, ?string $other): bool
    {
        return $other !== null && mb_strtolower((string) self::clean($value)) === mb_strtolower((string) self::clean($other));
    }

    private static function clean(?string $value): ?string
    {
        $clean = preg_replace('/\s+/u', ' ', (string) $value);

        return $clean === null ? null : trim($clean, ' ');
    }
}
