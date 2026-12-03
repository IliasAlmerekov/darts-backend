<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScratchDatabaseTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidParams(): iterable
    {
        yield 'SQLite driver' => [['driver' => 'pdo_sqlite'], 'ScratchDatabase needs a MySQL driver, got string.'];
        yield 'no driver' => [[], 'ScratchDatabase needs a MySQL driver, got null.'];
        yield 'port as string' => [['driver' => 'pdo_mysql', 'port' => '3306'], 'Connection param "port" is string, expected an int.'];
        yield 'host as int' => [['driver' => 'pdo_mysql', 'host' => 127], 'Connection param "host" is int, expected a string.'];
        yield 'dbname as int' => [['driver' => 'mysqli', 'dbname' => 1], 'Connection param "dbname" is int, expected a string.'];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('invalidParams')]
    public function testRejectsParamsItCannotPassToTheServer(array $params, string $message): void
    {
        $connection = self::createStub(Connection::class);
        $connection->method('getParams')->willReturn($params);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);

        new ScratchDatabase($connection, 'unused', '/nonexistent');
    }
}
