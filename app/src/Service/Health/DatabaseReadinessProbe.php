<?php

declare(strict_types=1);

namespace App\Service\Health;

use Doctrine\DBAL\Connection;
use Override;

final readonly class DatabaseReadinessProbe implements DatabaseReadinessProbeInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[Override]
    public function assertReady(): void
    {
        $this->connection->fetchOne('SELECT 1');
    }
}
