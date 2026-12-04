<?php

declare(strict_types=1);

namespace App\Service\Security;

/**
 * Deletes expired remember-me tokens from persistent storage.
 */
interface RememberedLoginTokenPurgerInterface
{
    public function purgeExpired(): void;
}
