<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQL84Platform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Ensures DATABASE_URL uses a three-segment MySQL 8.4 serverVersion so DBAL selects
 * MySQL84Platform (PHP's version_compare('8.4', '8.4.0', '>=') is false).
 */
final class DatabasePlatformTest extends KernelTestCase
{
    public function testDefaultConnectionUsesMySql84PlatformWithoutDeprecation(): void
    {
        $deprecations = [];
        set_error_handler(static function (int $severity, string $message) use (&$deprecations): bool {
            if (E_USER_DEPRECATED === $severity || E_DEPRECATED === $severity) {
                $deprecations[] = $message;
            }

            return false;
        });

        try {
            self::bootKernel();
            /** @var Connection $connection */
            $connection = static::getContainer()->get('doctrine.dbal.default_connection');
            $platform = $connection->getDatabasePlatform();
        } finally {
            restore_error_handler();
        }

        self::assertInstanceOf(MySQL84Platform::class, $platform);

        $mysqlDeprecations = array_values(array_filter(
            $deprecations,
            static fn (string $message): bool => str_contains($message, 'Support for MySQL < 8.4 is deprecated'),
        ));
        self::assertSame([], $mysqlDeprecations);
    }
}
