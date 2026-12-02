<?php

declare(strict_types=1);

namespace App\Tests\Util;

use App\Util\MutationProbe;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;

final class MutationProbeTest extends TestCase
{
    #[DoesNotPerformAssertions]
    public function testDouble(): void
    {
        MutationProbe::double(2);
    }
}
