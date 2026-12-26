<?php

declare(strict_types=1);

final class HeatQuantity
{
    /**
     * Dimplex formula:
     * total = (block 9-12 * 100000000) + (block 5-8 * 10000) + block 1-4
     */
    public static function combine(int $block14, int $block58, int $block912): int
    {
        return ($block912 * 100000000) + ($block58 * 10000) + $block14;
    }
}
