<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Version;
use LogicException;

/**
 * A throwaway MySQL database next to the test database, outside the DAMA test transaction.
 *
 * DAMA keeps one real transaction open for the whole run, so tests that need DDL or a
 * second connection that commits use a database of their own. Connections opened here
 * commit for real; drop() removes the database.
 *
 * @phpstan-import-type Params from DriverManager
 */
final class ScratchDatabase
{
    public readonly string $name;

    private readonly Connection $server;

    /** @var array<string, mixed> */
    private readonly array $serverParams;

    /** @var list<Connection> */
    private array $connections = [];

    /**
     * @param Connection $testConnection The test kernel's default connection, for its server parameters
     * @param string     $suffix         Names the database after the calling test
     * @param string     $projectDir     The kernel's project dir, for the migrations
     */
    public function __construct(Connection $testConnection, string $suffix, private readonly string $projectDir)
    {
        $params = $testConnection->getParams();
        $this->serverParams = $this->serverParams($params);
        $this->name = sprintf('%s_%s', $this->stringParam($params, 'dbname') ?? 'testphp_db', $suffix);
        $this->server = DriverManager::getConnection($this->serverParams);
        $this->server->executeStatement(sprintf('DROP DATABASE IF EXISTS `%s`', $this->name));
        $this->server->executeStatement(sprintf('CREATE DATABASE `%s`', $this->name));
    }

    /**
     * Keeps the params that reach the server, without the test database's name.
     *
     * @param array<mixed> $params The test connection's params
     *
     * @return Params
     */
    private function serverParams(array $params): array
    {
        $driver = $params['driver'] ?? null;
        if ('pdo_mysql' !== $driver && 'mysqli' !== $driver) {
            throw new LogicException(sprintf('ScratchDatabase needs a MySQL driver, got %s.', get_debug_type($driver)));
        }

        return array_filter([
            'driver' => $driver,
            'host' => $this->stringParam($params, 'host'),
            'port' => $this->intParam($params, 'port'),
            'user' => $this->stringParam($params, 'user'),
            'password' => $this->stringParam($params, 'password'),
            'charset' => $this->stringParam($params, 'charset'),
            'serverVersion' => $this->stringParam($params, 'serverVersion'),
        ], static fn (string|int|null $value): bool => null !== $value);
    }

    /**
     * @param array<mixed> $params
     */
    private function stringParam(array $params, string $key): ?string
    {
        $value = $params[$key] ?? null;
        if (null !== $value && !is_string($value)) {
            throw new LogicException(sprintf('Connection param "%s" is %s, expected a string.', $key, get_debug_type($value)));
        }

        return $value;
    }

    /**
     * @param array<mixed> $params
     */
    private function intParam(array $params, string $key): ?int
    {
        $value = $params[$key] ?? null;
        if (null !== $value && !is_int($value)) {
            throw new LogicException(sprintf('Connection param "%s" is %s, expected an int.', $key, get_debug_type($value)));
        }

        return $value;
    }

    /**
     * Opens a new connection to the scratch database.
     */
    public function connect(): Connection
    {
        $connection = DriverManager::getConnection([...$this->serverParams, 'dbname' => $this->name]);
        $this->connections[] = $connection;

        return $connection;
    }

    /**
     * Runs the migrations up to and including the given version, or all of them. Uses a
     * connection of its own: MySQL commits DDL implicitly, which leaves DBAL's transaction
     * nesting level on the migrating connection out of step with the server.
     */
    public function migrate(?string $version = null): void
    {
        $connection = DriverManager::getConnection([...$this->serverParams, 'dbname' => $this->name]);
        $dependencyFactory = DependencyFactory::fromConnection(
            new ConfigurationArray([
                'migrations_paths' => ['DoctrineMigrations' => $this->projectDir.'/migrations'],
            ]),
            new ExistingConnection($connection),
        );
        $dependencyFactory->getMetadataStorage()->ensureInitialized();
        $calculator = $dependencyFactory->getMigrationPlanCalculator();
        $target = $version ?? (string) $calculator->getMigrations()->getLast()->getVersion();
        $plan = $calculator->getPlanUntilVersion(new Version($target));
        $dependencyFactory->getMigrator()->migrate($plan, new MigratorConfiguration());
        $connection->close();
    }

    /**
     * Closes every connection and drops the database.
     */
    public function drop(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }
        $this->server->executeStatement(sprintf('DROP DATABASE IF EXISTS `%s`', $this->name));
        $this->server->close();
    }
}
