<?php

declare(strict_types=1);

namespace App\Service\Player;

use App\Exception\AvatarDirectoryUnavailableException;
use finfo;
use Override;
use Psr\Log\LoggerInterface;

/** Reads avatars from the configured directory. */
final readonly class AvatarStore implements AvatarStoreInterface
{
    public function __construct(private string $directory, private LoggerInterface $logger)
    {
    }

    /**
     * @return array{bytes: string, contentType: string}|null
     */
    #[Override]
    public function find(string $email): ?array
    {
        $this->assertDirectoryAvailable();
        if ($this->isInvalidEmail($email)) {
            return null;
        }

        foreach (['png' => 'image/png', 'jpg' => 'image/jpeg'] as $extension => $type) {
            $path = $this->directory.'/'.strtolower($email).'.'.$extension;
            if (!is_file($path)) {
                continue;
            }
            $bytes = $this->readValidAvatar($path, $type);
            if (null !== $bytes) {
                return ['bytes' => $bytes, 'contentType' => $type];
            }
        }

        return null;
    }

    private function assertDirectoryAvailable(): void
    {
        if (!is_dir($this->directory) || !is_readable($this->directory) || !is_executable($this->directory)) {
            $this->logger->error('Avatar directory is unavailable.');
            throw new AvatarDirectoryUnavailableException();
        }
    }

    private function isInvalidEmail(string $email): bool
    {
        return str_starts_with($email, '.') || str_contains($email, '/') || str_contains($email, '\\');
    }

    private function readValidAvatar(string $path, string $expectedType): ?string
    {
        $bytes = $this->readFileBytes($path);
        if (false === $bytes || new finfo(FILEINFO_MIME_TYPE)->buffer($bytes) !== $expectedType) {
            $this->logger->warning('Avatar file could not be read or has an invalid type.');

            return null;
        }

        return $bytes;
    }

    private function readFileBytes(string $path): string|false
    {
        set_error_handler(static fn (): bool => true);

        try {
            return file_get_contents($path);
        } finally {
            restore_error_handler();
        }
    }
}
