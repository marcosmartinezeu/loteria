<?php

declare(strict_types=1);

namespace App\Loteria;

final class PrizeChecker
{
    private const PROVISIONAL_PRIZE_LENGTHS = [
        'G' => 5,
        'Z' => 5,
        'Y' => 5,
        'P5' => 5,
        'P4' => 4,
        'P3' => 3,
        'P2' => 2,
        '1' => 1,
        'F' => 5,
        'H' => 5,
        'I' => 5,
        'R' => 5,
    ];

    private const EXACT_PRIZE_LABELS = [
        'G' => '1er premio',
        'Z' => '2º premio',
        'Y' => '3er premio',
        'H' => '4º premio',
        'I' => '5º premio',
        'F' => 'Premio especial',
        'P5' => 'Pedrea',
        'P4' => 'Extracción 4 cifras',
        'P3' => 'Extracción 3 cifras',
        'P2' => 'Extracción 2 cifras',
        '1' => 'Extracción 1 cifra',
        'R' => 'Reintegro',
    ];

    private const ASSOCIATED_PRIZE_LABELS = [
        'aproximacion1' => 'Aproximación 1er premio',
        'aproximacion2' => 'Aproximación 2º premio',
        'aproximacion3' => 'Aproximación 3er premio',
        'centena1' => 'Centena 1er premio',
        'centena2' => 'Centena 2º premio',
        'centena3' => 'Centena 3er premio',
        'centena41' => 'Centena 4º premio',
        'centena42' => 'Centena 4º premio',
        'terminacion1_4cifras' => 'Terminación 4 cifras 1er premio',
        'terminacion1_3cifras' => 'Terminación 3 cifras 1er premio',
        'terminacion1_2cifras' => 'Terminación 2 cifras 1er premio',
        'terminacion2_3cifras' => 'Terminación 3 cifras 2º premio',
        'terminacion2_2cifras' => 'Terminación 2 cifras 2º premio',
        'terminacion3_2cifras' => 'Terminación 2 cifras 3er premio',
        'reintegro_gordo' => 'Reintegro',
    ];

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

    /**
     * Mirrors the accumulation rules the official site applies to the
     * provisional endpoint: exact prize entries plus the associated prizes
     * derived from the first, second, third and fourth prizes.
     *
     * @param array<string, array{prize: int, types: list<string>}> $entries
     * @param array<string, array{prize: int}> $associated
     *
     * @return array{prize: int, types: list<string>}
     */
    public function calculateProvisional(array $entries, array $associated, string $number): array
    {
        $number = str_pad($number, 6, '0', STR_PAD_LEFT);
        $total = 0;
        $types = [];
        $numPrimero = null;
        $numSegundo = null;
        $numTercero = null;
        $numCuarto1 = null;
        $numCuarto2 = null;

        foreach ($entries as $decimo => $entry) {
            $decimo = str_pad((string) $decimo, 6, '0', STR_PAD_LEFT);
            $entryTypes = $entry['types'] ?? [];
            $prize = (int) ($entry['prize'] ?? 0);
            if ($entryTypes === [] || $prize <= 0) {
                continue;
            }

            $type = trim((string) $entryTypes[0]);
            if ($type === '') {
                continue;
            }

            $length = self::PROVISIONAL_PRIZE_LENGTHS[$type] ?? 5;
            if (substr($decimo, -$length) === substr($number, -$length)) {
                $total += $prize;
                foreach ($entryTypes as $entryType) {
                    $entryType = trim((string) $entryType);
                    if ($entryType === '') {
                        continue;
                    }

                    $label = self::EXACT_PRIZE_LABELS[$entryType] ?? $entryType;
                    if (!in_array($label, $types, true)) {
                        $types[] = $label;
                    }
                }
            }

            if ($length > 4) {
                if (str_contains($type, 'G')) {
                    $numPrimero = $decimo;
                } elseif (str_contains($type, 'Z')) {
                    $numSegundo = $decimo;
                } elseif (str_contains($type, 'Y')) {
                    $numTercero = $decimo;
                } elseif (str_contains($type, 'H')) {
                    if ($numCuarto1 === null) {
                        $numCuarto1 = $decimo;
                    } else {
                        $numCuarto2 = $decimo;
                    }
                }
            }
        }

        $numberInt = (int) $number;
        $addAssociated = function (string $key, bool $matches) use (&$total, &$types, $associated): void {
            if (!$matches) {
                return;
            }

            $prize = (int) ($associated[$key]['prize'] ?? 0);
            if ($prize <= 0) {
                return;
            }

            $total += $prize;
            $label = self::ASSOCIATED_PRIZE_LABELS[$key] ?? $key;
            if (!in_array($label, $types, true)) {
                $types[] = $label;
            }
        };

        if ($numPrimero !== null) {
            $addAssociated('aproximacion1', $this->isAdjacent($numberInt, (int) $numPrimero));
            $addAssociated('centena1', $number !== $numPrimero && substr($numPrimero, 1, 3) === substr($number, 1, 3));
            $addAssociated('terminacion1_4cifras', $number !== $numPrimero && substr($number, -4) === substr($numPrimero, -4));
            $addAssociated('terminacion1_3cifras', $number !== $numPrimero && substr($number, -3) === substr($numPrimero, -3));
            $addAssociated('terminacion1_2cifras', $number !== $numPrimero && substr($number, -2) === substr($numPrimero, -2));
            $addAssociated('reintegro_gordo', $number !== $numPrimero && substr($number, -1) === substr($numPrimero, -1));
        }

        if ($numSegundo !== null) {
            $addAssociated('aproximacion2', $this->isAdjacent($numberInt, (int) $numSegundo));
            $addAssociated('centena2', $number !== $numSegundo && substr($numSegundo, 1, 3) === substr($number, 1, 3));
            $addAssociated('terminacion2_3cifras', $number !== $numSegundo && substr($number, -3) === substr($numSegundo, -3));
            $addAssociated('terminacion2_2cifras', $number !== $numSegundo && substr($number, -2) === substr($numSegundo, -2));
        }

        if ($numTercero !== null) {
            $addAssociated('aproximacion3', $this->isAdjacent($numberInt, (int) $numTercero));
            $addAssociated('centena3', $number !== $numTercero && substr($numTercero, 1, 3) === substr($number, 1, 3));
            $addAssociated('terminacion3_2cifras', $number !== $numTercero && substr($number, -2) === substr($numTercero, -2));
        }

        if ($numCuarto1 !== null) {
            $addAssociated('centena41', $number !== $numCuarto1 && substr($numCuarto1, 1, 3) === substr($number, 1, 3));
        }

        if ($numCuarto2 !== null) {
            $addAssociated('centena42', $number !== $numCuarto2 && substr($numCuarto2, 1, 3) === substr($number, 1, 3));
        }

        return ['prize' => $total, 'types' => $types];
    }

    private function isAdjacent(int $number, int $prize): bool
    {
        return $number === ($prize + 1) % 100000 || $number === ($prize + 99999) % 100000;
    }
}
