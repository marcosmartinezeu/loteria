<?php

declare(strict_types=1);

namespace App\Loteria;

final readonly class DrawResult
{
    /**
     * @param array<string, array{prize: int, types: list<string>}> $numbers
     * @param array<string, array{prize: int}> $associatedPrizes
     */
    public function __construct(
        public int $drawId,
        public ?string $drawDate,
        public string $drawType,
        public int $defaultAmount,
        public bool $provisional,
        public array $numbers,
        public array $associatedPrizes = [],
    ) {
    }
}
