<?php

declare(strict_types=1);

namespace App\Tests\Service\ClientLog;

use App\Dto\ClientLogEntryRequest;
use App\Dto\ClientLogErrorRequest;
use App\Service\ClientLog\ClientLogService;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientLogServiceTest extends TestCase
{
    private TestHandler $handler;

    private ClientLogService $service;

    protected function setUp(): void
    {
        $this->handler = new TestHandler();
        $this->service = new ClientLogService(new Logger('client', [$this->handler]));
    }

    public function testLevelsMapToMonologLevels(): void
    {
        $this->service->record($this->entry(level: 'warn'), null);
        $this->service->record($this->entry(level: 'error'), null);

        self::assertSame([Level::Warning, Level::Error], array_map(static fn (LogRecord $record): Level => $record->level, $this->handler->getRecords()));
    }

    public function testFieldsAtTheirMaximumLengthAreKept(): void
    {
        $entry = $this->entry(event: str_repeat('é', 200));
        $entry->path = str_repeat('p', 500);
        $entry->release = str_repeat('r', 100);
        $entry->error = $this->error(str_repeat('n', 200), str_repeat('m', 2000), str_repeat('s', 8000));

        $record = $this->record($entry);

        self::assertSame(str_repeat('é', 200), $record->message);
        self::assertSame(str_repeat('p', 500), $record->context['path']);
        self::assertSame(str_repeat('r', 100), $record->context['release']);
        self::assertSame(['name' => str_repeat('n', 200), 'message' => str_repeat('m', 2000), 'stack' => str_repeat('s', 8000)], $record->context['error']);
    }

    public function testFieldsOverTheirMaximumLengthAreTruncatedByCharacter(): void
    {
        $entry = $this->entry(event: 'A'.str_repeat('é', 200));
        $entry->path = str_repeat('p', 501);
        $entry->release = str_repeat('r', 101);
        $entry->error = $this->error(str_repeat('n', 201), str_repeat('m', 2001), str_repeat('s', 8001));

        $record = $this->record($entry);

        self::assertSame('A'.str_repeat('é', 199).'[TRUNCATED]', $record->message);
        self::assertSame(str_repeat('p', 500).'[TRUNCATED]', $record->context['path']);
        self::assertSame(str_repeat('r', 100).'[TRUNCATED]', $record->context['release']);
        self::assertSame([
            'name' => str_repeat('n', 200).'[TRUNCATED]',
            'message' => str_repeat('m', 2000).'[TRUNCATED]',
            'stack' => str_repeat('s', 8000).'[TRUNCATED]',
        ], $record->context['error']);
    }

    public function testEntryKeepsItsTimeAndClientIp(): void
    {
        $record = $this->record($this->entry(), '198.51.100.4');

        self::assertSame('2026-12-04T10:15:00Z', $record->context['occurredAt']);
        self::assertSame('198.51.100.4', $record->context['clientIp']);
    }

    public function testErrorWithoutFieldsKeepsNulls(): void
    {
        $entry = $this->entry();
        $entry->error = new ClientLogErrorRequest();

        self::assertSame(['name' => null, 'message' => null, 'stack' => null], $this->record($entry)->context['error']);
    }

    public function testContextStringsAreTruncated(): void
    {
        $entry = $this->entry();
        $entry->context = ['kept' => str_repeat('k', 1000), 'cut' => str_repeat('c', 1001)];

        self::assertSame(['kept' => str_repeat('k', 1000), 'cut' => str_repeat('c', 1000).'[TRUNCATED]'], $this->record($entry)->context['context']);
    }

    public function testScalarContextIsKept(): void
    {
        $entry = $this->entry();
        $entry->context = ['count' => 3, 'ratio' => 0.5, 'ok' => false, 'none' => null];

        self::assertSame(['count' => 3, 'ratio' => 0.5, 'ok' => false, 'none' => null], $this->record($entry)->context['context']);
    }

    public function testContextKeepsFiveLevels(): void
    {
        $entry = $this->entry();
        $entry->context = ['a' => ['b' => ['c' => ['d' => ['e' => 'deepest kept']]]]];

        self::assertSame(['a' => ['b' => ['c' => ['d' => ['e' => 'deepest kept']]]]], $this->record($entry)->context['context']);
    }

    public function testContextBelowFiveLevelsIsTruncated(): void
    {
        $entry = $this->entry();
        $entry->context = ['a' => ['b' => ['c' => ['d' => ['e' => ['f' => 'gone']]]]]];

        self::assertSame(['a' => ['b' => ['c' => ['d' => ['e' => '[TRUNCATED]']]]]], $this->record($entry)->context['context']);
    }

    public function testArrayOfFiftyEntriesIsKept(): void
    {
        $entry = $this->entry();
        $entry->context = range(1, 50);

        self::assertSame(range(1, 50), $this->record($entry)->context['context']);
    }

    public function testArrayOverFiftyEntriesKeepsTheFirstFiftyAndCountsTheRest(): void
    {
        $entry = $this->entry();
        $entry->context = ['items' => range(1, 53)];

        self::assertSame(['items' => [...range(1, 50), '[TRUNCATED]' => 3]], $this->record($entry)->context['context']);
    }

    #[DataProvider('sensitiveKeyProvider')]
    public function testSensitiveContextKeyIsRedactedAtAnyDepth(string $key): void
    {
        $entry = $this->entry();
        $entry->context = ['request' => [$key => ['nested' => 'secret value'], 'url' => '/api/games']];

        self::assertSame(['request' => [$key => '[REDACTED]', 'url' => '/api/games']], $this->record($entry)->context['context']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sensitiveKeyProvider(): iterable
    {
        foreach (['authorization', 'cookie', 'csrf', 'invitationlink', 'password', 'secret', 'session', 'token'] as $key) {
            yield $key => [$key];
        }
        yield 'mixed case' => ['Authorization'];
        yield 'inside a longer key' => ['x-csrf-header'];
        yield 'camel case' => ['invitationLink'];
        yield 'suffix' => ['refreshToken'];
    }

    public function testHarmlessKeysAreNotRedacted(): void
    {
        $entry = $this->entry();
        $entry->context = ['gameId' => 1, 'player' => 'alice', 'route' => '/start'];

        self::assertSame(['gameId' => 1, 'player' => 'alice', 'route' => '/start'], $this->record($entry)->context['context']);
    }

    private function record(ClientLogEntryRequest $entry, ?string $clientIp = null): LogRecord
    {
        $this->service->record($entry, $clientIp);
        $records = $this->handler->getRecords();
        self::assertCount(1, $records);

        return $records[0];
    }

    private function entry(string $level = 'error', string $event = 'window.error'): ClientLogEntryRequest
    {
        $entry = new ClientLogEntryRequest();
        $entry->level = $level;
        $entry->event = $event;
        $entry->occurredAt = '2026-12-04T10:15:00Z';

        return $entry;
    }

    private function error(string $name, string $message, string $stack): ClientLogErrorRequest
    {
        $error = new ClientLogErrorRequest();
        $error->name = $name;
        $error->message = $message;
        $error->stack = $stack;

        return $error;
    }
}
