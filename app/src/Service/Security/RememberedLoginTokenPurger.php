<?php

declare(strict_types=1);

namespace App\Service\Security;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Override;

/**
 * Deletes remember-me tokens nobody can use anymore.
 *
 * A browser stops sending an expired cookie, so its row is never consumed or logged out.
 * Without this, every player who returns after a week away leaves one more dead row behind.
 */
final readonly class RememberedLoginTokenPurger implements RememberedLoginTokenPurgerInterface
{
    public function __construct(
        private Connection $connection,
        private int $lifetime,
    ) {
    }

    #[Override]
    public function purgeExpired(): void
    {
        $threshold = new DateTimeImmutable(sprintf('-%d seconds', $this->lifetime));

        $this->connection->executeStatement(
            'DELETE FROM rememberme_token WHERE lastUsed < :threshold',
            ['threshold' => $threshold],
            ['threshold' => Types::DATETIME_IMMUTABLE],
        );
    }
}
