<?php

declare(strict_types=1);

namespace App\Loteria;

final readonly class DrawState
{
    public function __construct(
        public bool $inProgress,
        public int $currentDrawId,
        public int $christmasDrawId,
        public int $childDrawId,
    ) {
    }
}
