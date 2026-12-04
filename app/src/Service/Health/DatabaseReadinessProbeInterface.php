<?php

declare(strict_types=1);

namespace App\Service\Health;

/**
 * Checks whether the primary database accepts queries for readiness probes.
 */
interface DatabaseReadinessProbeInterface
{
    public function assertReady(): void;
}
