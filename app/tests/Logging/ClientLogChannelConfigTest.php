<?php

declare(strict_types=1);

namespace App\Tests\Logging;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * In prod, the `client` channel (#346) reaches stderr once per entry and from warning level on,
 * without the fingers_crossed buffer that drops a warning unless the request also logs an error.
 */
final class ClientLogChannelConfigTest extends TestCase
{
    public function testProdWritesClientWarningsToStderrOnceAndWithoutBuffer(): void
    {
        $handlers = $this->prodHandlers();

        $routes = [];
        foreach ($this->topLevelHandlers($handlers) as $name => $handler) {
            if (!$this->accepts($handler, 'client')) {
                continue;
            }
            $sink = $handler;
            if ('fingers_crossed' === $handler['type']) {
                self::assertIsString($handler['handler'] ?? null);
                $sink = $handlers[$handler['handler']];
            }
            if ('stream' === $sink['type'] && 'php://stderr' === $sink['path']) {
                $routes[] = $name;
            }
        }

        self::assertSame(['client'], $routes, 'Handlers that write client entries to stderr.');
        self::assertSame('stream', $handlers['client']['type']);
        self::assertSame('warning', $handlers['client']['level']);
        self::assertSame('monolog.formatter.json', $handlers['client']['formatter']);
    }

    public function testClientChannelIsDeclared(): void
    {
        $config = Yaml::parseFile($this->configPath());
        self::assertIsArray($config);
        self::assertIsArray($config['monolog'] ?? null);
        self::assertIsArray($config['monolog']['channels'] ?? null);

        self::assertContains('client', $config['monolog']['channels']);
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function prodHandlers(): array
    {
        $config = Yaml::parseFile($this->configPath());
        self::assertIsArray($config);
        self::assertIsArray($config['when@prod'] ?? null);
        self::assertIsArray($config['when@prod']['monolog'] ?? null);
        $handlers = $config['when@prod']['monolog']['handlers'] ?? null;
        self::assertIsArray($handlers);

        $typed = [];
        foreach ($handlers as $name => $handler) {
            self::assertIsString($name);
            self::assertIsArray($handler);
            $typed[$name] = $handler;
        }

        return $typed;
    }

    /**
     * Handlers Monolog calls directly: those no fingers_crossed handler wraps.
     *
     * @param array<string, array<mixed>> $handlers
     *
     * @return array<string, array<mixed>>
     */
    private function topLevelHandlers(array $handlers): array
    {
        $nested = array_column($handlers, 'handler');

        return array_filter($handlers, static fn (string $name): bool => !in_array($name, $nested, true), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param array<mixed> $handler
     */
    private function accepts(array $handler, string $channel): bool
    {
        $channels = $handler['channels'] ?? null;
        if (null === $channels) {
            return true;
        }
        self::assertIsArray($channels);
        if (in_array('!'.$channel, $channels, true)) {
            return false;
        }
        $included = array_filter($channels, static fn (mixed $entry): bool => is_string($entry) && !str_starts_with($entry, '!'));

        return [] === $included || in_array($channel, $included, true);
    }

    private function configPath(): string
    {
        return dirname(__DIR__, 2).'/config/packages/monolog.yaml';
    }
}
