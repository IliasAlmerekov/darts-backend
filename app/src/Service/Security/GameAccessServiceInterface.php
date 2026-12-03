<?php

declare(strict_types=1);

namespace App\Service\Security;

use App\Entity\User;

/**
 * Contract for game access checks.
 */
interface GameAccessServiceInterface
{
    /**
     * Ensure an authenticated user is present.
     */
    public function requireAuthenticatedUser(): User;

    /**
     * Ensure the current user is admin.
     */
    public function assertAdmin(): User;
}
