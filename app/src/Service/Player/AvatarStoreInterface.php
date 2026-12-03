<?php

declare(strict_types=1);

namespace App\Service\Player;

/** Reads avatar images by email. */
interface AvatarStoreInterface
{
    /**
     * @return array{bytes: string, contentType: string}|null
     */
    public function find(string $email): ?array;
}
