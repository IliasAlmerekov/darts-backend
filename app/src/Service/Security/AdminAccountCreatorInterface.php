<?php

declare(strict_types=1);

namespace App\Service\Security;

use App\Entity\User;

/**
 * Persists a new administrator account with a hashed password.
 */
interface AdminAccountCreatorInterface
{
    public function create(string $email, string $username, string $plainPassword): User;
}
