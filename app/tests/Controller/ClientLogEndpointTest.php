<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use JsonException;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Posts client log entries to /api/client-logs through the real kernel and reads what lands
 * on the `client` log channel (#346).
 */
final class ClientLogEndpointTest extends WebTestCase
{
    private const string PATH = '/api/client-logs';

    /** The test kernel's own origin. */
    private const array SAME_ORIGIN = ['HTTP_ORIGIN' => 'http://localhost'];

    private KernelBrowser $client;

    private TestHandler $handler;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $logger = self::getContainer()->get('monolog.logger.client');
        $this->handler = new TestHandler();
        $logger->pushHandler($this->handler);
    }

    public function testValidEntryIsLoggedOnceOnTheClientChannel(): void
    {
        $this->post($this->json($this->validEntry()), self::SAME_ORIGIN + ['REMOTE_ADDR' => '203.0.113.7']);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame('', (string) $this->client->getResponse()->getContent());
        $records = $this->records();
        self::assertCount(1, $records);
        $record = $records[0];
        self::assertSame('client', $record->channel);
        self::assertSame(Level::Error, $record->level);
        self::assertSame('window.error', $record->message);
        self::assertSame('2026-12-04T10:15:00.000Z', $record->context['occurredAt']);
        self::assertSame('/game/42', $record->context['path']);
        self::assertSame('a1b2c3d', $record->context['release']);
        self::assertSame(['name' => 'TypeError', 'message' => 'x is undefined', 'stack' => 'at foo (app.js:1:1)'], $record->context['error']);
        self::assertSame(['gameId' => 42, 'nested' => ['ok' => true]], $record->context['context']);
        self::assertSame('203.0.113.7', $record->context['clientIp']);
    }

    public function testEntryWithoutSessionIsAccepted(): void
    {
        self::assertSame([], $this->client->getCookieJar()->all(), 'No session or remember-me cookie is sent.');

        $this->post($this->json($this->validEntry()), self::SAME_ORIGIN);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertCount(1, $this->records());
    }

    public function testWarnEntryIsLoggedAtWarningLevel(): void
    {
        $this->post($this->json(['level' => 'warn'] + $this->validEntry()), self::SAME_ORIGIN);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $records = $this->records();
        self::assertCount(1, $records);
        self::assertSame(Level::Warning, $records[0]->level);
    }

    public function testOnlyRequiredFieldsAreEnough(): void
    {
        $this->post($this->json(['level' => 'warn', 'event' => 'route.missing', 'occurredAt' => '2026-12-04T10:15:00+01:00']), self::SAME_ORIGIN);

        $records = $this->records();
        self::assertCount(1, $records);
        self::assertSame('route.missing', $records[0]->message);
        self::assertNull($records[0]->context['path']);
        self::assertNull($records[0]->context['error']);
        self::assertNull($records[0]->context['context']);
    }

    public function testEmptyErrorObjectIsLogged(): void
    {
        $body = $this->json(['error' => new stdClass()] + $this->validEntry());
        self::assertStringContainsString('"error":{}', $body);

        $this->post($body, self::SAME_ORIGIN);

        $records = $this->records();
        self::assertCount(1, $records);
        self::assertSame(['name' => null, 'message' => null, 'stack' => null], $records[0]->context['error']);
    }

    public function testSameOriginFetchSiteWithoutOriginIsAccepted(): void
    {
        $this->post($this->json($this->validEntry()), ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertCount(1, $this->records());
    }

    public function testTextPlainBodyIsLoggedLikeJson(): void
    {
        $this->post($this->json($this->validEntry()), self::SAME_ORIGIN, 'text/plain;charset=UTF-8');

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $records = $this->records();
        self::assertCount(1, $records);
        self::assertSame('window.error', $records[0]->message);
    }

    public function testUnknownFieldDoesNotDropTheEntry(): void
    {
        $this->post($this->json($this->validEntry() + ['sessionId' => 'abc']), self::SAME_ORIGIN);

        self::assertCount(1, $this->records());
        self::assertArrayNotHasKey('sessionId', $this->records()[0]->context);
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('foreignOriginProvider')]
    public function testForeignOriginIsRejectedAndNotLogged(array $server): void
    {
        $this->post($this->json($this->validEntry()), $server);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('CROSS_ORIGIN_REQUEST', $body['error']);
        self::assertSame([], $this->records());
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function foreignOriginProvider(): iterable
    {
        yield 'foreign Origin' => [['HTTP_ORIGIN' => 'https://evil.example']];
        yield 'cross-site Sec-Fetch-Site' => [['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_ORIGIN' => 'http://localhost']];
    }

    public function testRequestWithoutOriginHeadersIsDropped(): void
    {
        $this->post($this->json($this->validEntry()), []);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame([], $this->records());
    }

    public function testThirtyFirstRequestFromOneIpInAMinuteIsDropped(): void
    {
        $ip = ['REMOTE_ADDR' => '203.0.113.31'];
        for ($i = 0; $i < 30; ++$i) {
            $this->post($this->json($this->validEntry()), self::SAME_ORIGIN + $ip);
        }
        self::assertCount(30, $this->records());

        $this->post($this->json($this->validEntry()), self::SAME_ORIGIN + $ip);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertCount(30, $this->records());

        $this->post($this->json($this->validEntry()), self::SAME_ORIGIN + ['REMOTE_ADDR' => '203.0.113.32']);
        self::assertCount(31, $this->records());
    }

    public function testDroppedRequestsCountTowardsTheLimit(): void
    {
        $ip = ['REMOTE_ADDR' => '203.0.113.33'];
        for ($i = 0; $i < 30; ++$i) {
            $this->post('{', self::SAME_ORIGIN + $ip);
        }

        $this->post($this->json($this->validEntry()), self::SAME_ORIGIN + $ip);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame([], $this->records());
    }

    public function testBodyOfExactlySixteenKilobytesIsLogged(): void
    {
        $this->post($this->bodyOfLength(16384), self::SAME_ORIGIN);

        self::assertCount(1, $this->records());
    }

    public function testBodyOverSixteenKilobytesIsDropped(): void
    {
        $this->post($this->bodyOfLength(16385), self::SAME_ORIGIN);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame([], $this->records());
    }

    public function testOverlongFieldsAndDeepContextAreTruncated(): void
    {
        $deep = ['l1' => ['l2' => ['l3' => ['l4' => ['l5' => ['l6' => 'gone']]]]]];
        $this->post($this->json([
            'event' => str_repeat('e', 300),
            'error' => ['name' => 'Error', 'message' => 'm', 'stack' => str_repeat('s', 9000)],
            'context' => $deep,
        ] + $this->validEntry()), self::SAME_ORIGIN);

        $records = $this->records();
        self::assertCount(1, $records);
        self::assertSame(str_repeat('e', 200).'[TRUNCATED]', $records[0]->message);
        self::assertIsArray($records[0]->context['error']);
        self::assertSame(str_repeat('s', 8000).'[TRUNCATED]', $records[0]->context['error']['stack']);
        self::assertSame(['l1' => ['l2' => ['l3' => ['l4' => ['l5' => '[TRUNCATED]']]]]], $records[0]->context['context']);
    }

    public function testSensitiveContextKeyIsRedacted(): void
    {
        $this->post($this->json(['context' => ['request' => ['Authorization' => 'Bearer abc', 'url' => '/api/games']]] + $this->validEntry()), self::SAME_ORIGIN);

        $records = $this->records();
        self::assertCount(1, $records);
        self::assertSame(['request' => ['Authorization' => '[REDACTED]', 'url' => '/api/games']], $records[0]->context['context']);
    }

    public function testMalformedBodyLeavesOnlyADebugLineOnTheAppChannel(): void
    {
        $appHandler = new TestHandler();
        self::getContainer()->get('monolog.logger')->pushHandler($appHandler);

        $this->post('{"level":', self::SAME_ORIGIN);

        self::assertSame([], $this->records());
        $dropped = array_values(array_filter(
            $appHandler->getRecords(),
            static fn (LogRecord $record): bool => 'Dropped a malformed client log entry.' === $record->message,
        ));
        self::assertCount(1, $dropped);
        self::assertSame(Level::Debug, $dropped[0]->level);
        self::assertSame(JsonException::class, $dropped[0]->context['exception']);
    }

    #[DataProvider('droppedBodyProvider')]
    public function testMalformedOrInvalidBodyIsDropped(string $body): void
    {
        $this->post($body, self::SAME_ORIGIN);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame('', (string) $this->client->getResponse()->getContent());
        self::assertSame([], $this->records());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function droppedBodyProvider(): iterable
    {
        $valid = ['level' => 'error', 'event' => 'window.error', 'occurredAt' => '2026-12-04T10:15:00Z'];
        $without = static function (string $key) use ($valid): string {
            unset($valid[$key]);

            return (string) json_encode($valid);
        };

        yield 'empty body' => [''];
        yield 'malformed JSON' => ['{"level":'];
        yield 'JSON string' => ['"window.error"'];
        yield 'JSON null' => ['null'];
        yield 'JSON number' => ['42'];
        yield 'missing level' => [$without('level')];
        yield 'missing event' => [$without('event')];
        yield 'missing occurredAt' => [$without('occurredAt')];
        yield 'unknown level' => [(string) json_encode(['level' => 'info'] + $valid)];
        yield 'blank event' => [(string) json_encode(['event' => ''] + $valid)];
        yield 'event not a string' => [(string) json_encode(['event' => 42] + $valid)];
        yield 'occurredAt not ISO 8601' => [(string) json_encode(['occurredAt' => '04.12.2026 10:15'] + $valid)];
        yield 'occurredAt with a trailing newline' => [(string) json_encode(['occurredAt' => "2026-12-04T10:15:00Z\n"] + $valid)];
        yield 'occurredAt without time zone' => [(string) json_encode(['occurredAt' => '2026-12-04T10:15:00'] + $valid)];
        yield 'error not an object' => [(string) json_encode(['error' => 'boom'] + $valid)];
        yield 'error a JSON list' => [(string) json_encode(['error' => ['TypeError', 'boom']] + $valid)];
        yield 'path not a string' => [(string) json_encode(['path' => 42] + $valid)];
        yield 'error stack not a string' => [(string) json_encode(['error' => ['stack' => ['a']]] + $valid)];
    }

    /**
     * @param array<string, string> $server
     */
    private function post(string $body, array $server, string $contentType = 'application/json'): void
    {
        $this->client->request(Request::METHOD_POST, self::PATH, [], [], $server + ['CONTENT_TYPE' => $contentType], $body);
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function json(array $entry): string
    {
        return json_encode($entry, JSON_THROW_ON_ERROR);
    }

    /** A valid entry whose JSON body is exactly $bytes long, padded in `context`. */
    private function bodyOfLength(int $bytes): string
    {
        $entry = ['context' => ['padding' => '']] + $this->validEntry();
        $entry['context']['padding'] = str_repeat('p', $bytes - strlen($this->json($entry)));
        $body = $this->json($entry);
        self::assertSame($bytes, strlen($body));

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    private function validEntry(): array
    {
        return [
            'level' => 'error',
            'event' => 'window.error',
            'occurredAt' => '2026-12-04T10:15:00.000Z',
            'path' => '/game/42',
            'release' => 'a1b2c3d',
            'context' => ['gameId' => 42, 'nested' => ['ok' => true]],
            'error' => ['name' => 'TypeError', 'message' => 'x is undefined', 'stack' => 'at foo (app.js:1:1)'],
        ];
    }

    /**
     * @return list<LogRecord>
     */
    private function records(): array
    {
        return array_values(array_filter($this->handler->getRecords(), static fn (LogRecord $record): bool => 'client' === $record->channel));
    }
}
