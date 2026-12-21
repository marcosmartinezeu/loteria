<?php

declare(strict_types=1);

namespace App\Loteria;

final class PrizeChecker
{
    public function normalizeNumber(string $value): string
    {
        $value = trim($value);
        if (!preg_match('/^\d+$/', $value)) {
            throw new \InvalidArgumentException(sprintf('Número inválido "%s": debe contener solo dígitos.', $value));
        }

        $value = ltrim($value, '0');
        if ($value === '') {
            $value = '0';
        }

        if (strlen($value) > 5) {
            throw new \InvalidArgumentException(sprintf('Número inválido "%s": debe tener entre 1 y 5 cifras.', $value));
        }

        return str_pad($value, 6, '0', STR_PAD_LEFT);
    }

    public function displayNumber(string $normalizedNumber): string
    {
        return substr($normalizedNumber, -5);
    }

    /**
     * @param array{prize: int, types: list<string>} $entry
     */
    public function prizeInEuros(array $entry, int $defaultAmount, float $betAmount): float
    {
        $prize = (int) ($entry['prize'] ?? 0);
        if ($prize <= 0) {
            return 0.0;
        }

        if ($defaultAmount <= 0) {
            return round($prize / 100, 2);
        }

        return round($prize / $defaultAmount * $betAmount, 2);
    }
}
