<?php

declare(strict_types=1);

namespace App\Util;

final class MutationProbe
{
    public static function double(int $value): int
    {
        return $value * 2;
    }
}
