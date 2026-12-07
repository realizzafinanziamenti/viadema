<?php

namespace App\Services\Fides;

final class CommercialCatalog
{
    public function rows(): array
    {
        $path = config('fides.catalog_path');
        if (! is_string($path) || ! is_readable($path)) {
            throw new FidesException('catalog');
        }
        $handle = fopen($path, 'rb');
        try {
            $header = fgetcsv($handle, 0, ';', '"', '');
            if (! $header || trim($header[0], "\xEF\xBB\xBF ") !== 'Banca' || ($header[4] ?? '') !== 'Codice tabella') {
                throw new FidesException('catalog');
            }
            $rows = [];
            while (($row = fgetcsv($handle, 0, ';', '"', '')) !== false) {
                if ($row === [null]) {
                    continue;
                }
                $row = array_map(fn ($v) => trim((string) $v), $row);
                if (count($row) < 9 || ! preg_match('/^\d{1,5}$/D', $row[0]) || ! preg_match('/^[A-Z0-9]{2}$/D', $row[2]) || ! preg_match('/^[A-Z0-9]{1,3}$/D', $row[4]) || ! preg_match('/^\d{1,9}$/D', $row[6]) || ! in_array($row[8], ['V', 'I', 'E'], true)) {
                    throw new FidesException('catalog');
                }
                $id = hash('sha256', implode('|', [$row[0], $row[2], $row[4], $row[6], $row[8]]));
                $rows[$id] = ['id' => $id, 'bank' => $row[0], 'product' => $row[2], 'table' => $row[4], 'insurance' => $row[6], 'policy' => $row[8], 'label' => mb_convert_encoding("{$row[3]} / {$row[4]} / {$row[7]} ({$row[8]})", 'UTF-8', 'UTF-8,Windows-1252')];
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    public function select(string $lifeId, ?string $employmentId): array
    {
        $rows = $this->rows();
        $life = $rows[$lifeId] ?? null;
        // E is deliberately not interpreted without Fides' policy code dictionary.
        if (! $life || $life['policy'] !== 'V') {
            throw new FidesException('catalog');
        }
        $employment = $employmentId ? ($rows[$employmentId] ?? null) : null;
        if ($employmentId && (! $employment || $employment['policy'] !== 'I' || array_intersect_key($employment, array_flip(['bank', 'product', 'table'])) !== array_intersect_key($life, array_flip(['bank', 'product', 'table'])))) {
            throw new FidesException('catalog');
        }

        return $life + ['employment_insurance' => $employment['insurance'] ?? null];
    }
}
