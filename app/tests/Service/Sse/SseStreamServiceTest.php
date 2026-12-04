<?php

declare(strict_types=1);

namespace App\Service\Sse;

function connection_aborted(): bool
{
    $rawCalls = $GLOBALS['__sse_connection_aborted_calls'] ?? 0;
    $calls = is_int($rawCalls) ? $rawCalls : 0;
    ++$calls;
    $GLOBALS['__sse_connection_aborted_calls'] = $calls;
    $rawFalseLoops = $GLOBALS['__sse_connection_aborted_false_loops'] ?? 1;
    $falseLoops = is_int($rawFalseLoops) ? $rawFalseLoops : 1;

    return $calls > $falseLoops;
}

function ob_get_level(): int
{
    $level = $GLOBALS['__sse_ob_get_level'] ?? 1;

    return is_int($level) ? $level : 1;
}

function ob_flush(): bool
{
    $calls = $GLOBALS['__sse_ob_flush_calls'] ?? 0;
    $GLOBALS['__sse_ob_flush_calls'] = (is_int($calls) ? $calls : 0) + 1;

    return true;
}

function flush(): void
{
    $calls = $GLOBALS['__sse_flush_calls'] ?? 0;
    $GLOBALS['__sse_flush_calls'] = (is_int($calls) ? $calls : 0) + 1;
}

/**
 * @return ($asFloat is true ? float : string)
 */
function microtime(bool $asFloat = false): float|string
{
    $rawTick = $GLOBALS['__sse_microtime_tick'] ?? 0;
    $tick = is_int($rawTick) ? $rawTick : 0;
    $rawStart = $GLOBALS['__sse_microtime_start'] ?? 1000.0;
    $start = is_float($rawStart) || is_int($rawStart) ? (float) $rawStart : 1000.0;
    $rawStep = $GLOBALS['__sse_microtime_step'] ?? 0.05;
    $step = is_float($rawStep) || is_int($rawStep) ? (float) $rawStep : 0.05;
    $value = $start + ($tick * $step);
    $GLOBALS['__sse_microtime_tick'] = $tick + 1;

    return $asFloat ? $value : (string) $value;
}

function usleep(int $microseconds): int
{
    if (!isset($GLOBALS['__sse_usleep_calls']) || !is_array($GLOBALS['__sse_usleep_calls'])) {
        $GLOBALS['__sse_usleep_calls'] = [];
        $GLOBALS['__sse_ob_get_level'] = 1;
        $GLOBALS['__sse_ob_flush_calls'] = 0;
        $GLOBALS['__sse_flush_calls'] = 0;
    }

    $GLOBALS['__sse_usleep_calls'][] = $microseconds;

    return 0;
}

namespace App\Tests\Service\Sse;

use App\Enum\GameStatus;
use App\Repository\GamePlayersRepositoryInterface;
use App\Repository\GameRepositoryInterface;
use App\Service\Sse\SseStreamService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * The room stream serves only the lobby (ADR 0001, #30).
 */
final class SseStreamServiceTest extends TestCase
{
    private GamePlayersRepositoryInterface&Stub $gamePlayersRepository;
    private GameRepositoryInterface&Stub $gameRepository;
    private SseStreamService $service;

    protected function setUp(): void
    {
        $GLOBALS['__sse_connection_aborted_calls'] = 0;
        $GLOBALS['__sse_connection_aborted_false_loops'] = PHP_INT_MAX;
        $GLOBALS['__sse_microtime_tick'] = 0;
        $GLOBALS['__sse_microtime_start'] = 1000.0;
        $GLOBALS['__sse_microtime_step'] = 0.5;
        $GLOBALS['__sse_usleep_calls'] = [];
        $GLOBALS['__sse_ob_get_level'] = 1;
        $GLOBALS['__sse_ob_flush_calls'] = 0;
        $GLOBALS['__sse_flush_calls'] = 0;

        $this->gamePlayersRepository = self::createStub(GamePlayersRepositoryInterface::class);
        $this->gameRepository = self::createStub(GameRepositoryInterface::class);
        $this->service = new SseStreamService($this->gamePlayersRepository, $this->gameRepository);
    }

    public function testLobbyStreamSendsPlayersWhenAParticipantJoinsOrLeaves(): void
    {
        $GLOBALS['__sse_connection_aborted_false_loops'] = 8;
        $this->gameRepository->method('findStatus')->willReturn(GameStatus::Lobby);
        $one = [['id' => 1, 'name' => 'u1', 'position' => 1]];
        $two = [...$one, ['id' => 2, 'name' => 'u2', 'position' => 2]];
        $this->gamePlayersRepository->method('findPlayersWithUserInfo')
            ->willReturnOnConsecutiveCalls($one, $one, $two, $one);

        $response = $this->service->createPlayerStream(42);
        $output = $this->runStream($response->getCallback());

        self::assertSame('text/event-stream', $response->headers->get('Content-Type'));
        self::assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));
        self::assertSame('keep-alive', $response->headers->get('Connection'));
        self::assertSame('no', $response->headers->get('X-Accel-Buffering'));
        self::assertSame(
            [
                ['players' => $one, 'count' => 1],
                ['players' => $two, 'count' => 2],
                ['players' => $one, 'count' => 1],
            ],
            $this->playersEvents($output),
        );
        self::assertStringNotContainsString('event: throw', $output);
    }

    /**
     * @return iterable<string, array{GameStatus|null}>
     */
    public static function statusAfterTheLobby(): iterable
    {
        yield 'started' => [GameStatus::Started];
        yield 'aborted' => [GameStatus::Aborted];
        yield 'deleted' => [null];
    }

    #[DataProvider('statusAfterTheLobby')]
    public function testStreamEndsWithinOnePollIntervalAfterTheGameLeavesTheLobby(?GameStatus $status): void
    {
        $this->gameRepository->method('findStatus')
            ->willReturnOnConsecutiveCalls(GameStatus::Lobby, GameStatus::Lobby, $status);
        $this->gamePlayersRepository->method('findPlayersWithUserInfo')->willReturn([]);

        $output = $this->runStream($this->service->createPlayerStream(7)->getCallback());

        // The clock starts at 1000.0 and moves 0.5 s per read. Status polls run at 1000.5,
        // 1001.5 and 1002.5; the stream stops at the third one, one poll after the start.
        self::assertEqualsWithDelta(1002.5, $this->lastClockReading(), 0.001);
        self::assertCount(1, $this->playersEvents($output));
        self::assertStringNotContainsString('event: throw', $output);
    }

    public function testStreamEndsAfterTheLifetimeCapWhileTheGameStaysInTheLobby(): void
    {
        $this->gameRepository->method('findStatus')->willReturn(GameStatus::Lobby);
        $this->gamePlayersRepository->method('findPlayersWithUserInfo')->willReturn([]);
        $service = new SseStreamService($this->gamePlayersRepository, $this->gameRepository, maxLifetimeSeconds: 2.0);

        // The client never disconnects, so only the cap ends the loop. The clock starts at
        // 1000.0 and moves 0.5 s per read: idle loops at 1000.5, 1001.0 and 1001.5, then
        // the cap closes the stream at 1002.0.
        $this->runStream($service->createPlayerStream(7)->getCallback());

        self::assertEqualsWithDelta(1002.0, $this->lastClockReading(), 0.001);
        $usleepCalls = $GLOBALS['__sse_usleep_calls'] ?? null;
        self::assertIsArray($usleepCalls);
        self::assertCount(3, $usleepCalls);
    }

    public function testStreamOnAGameOutsideTheLobbySendsNoEvent(): void
    {
        $this->gameRepository->method('findStatus')->willReturn(GameStatus::Finished);
        $this->gamePlayersRepository->method('findPlayersWithUserInfo')->willReturn([['id' => 1, 'name' => 'u1', 'position' => 1]]);

        $output = $this->runStream($this->service->createPlayerStream(7)->getCallback());

        self::assertStringNotContainsString('event:', $output);
        self::assertSame(1, $GLOBALS['__sse_ob_flush_calls']);
        self::assertSame(1, $GLOBALS['__sse_flush_calls']);
    }

    public function testStreamSkipsObFlushWhenNoOutputBufferIsActive(): void
    {
        $GLOBALS['__sse_ob_get_level'] = 0;
        $this->gameRepository->method('findStatus')->willReturn(GameStatus::Finished);

        $this->runStream($this->service->createPlayerStream(7)->getCallback());

        self::assertSame(0, $GLOBALS['__sse_ob_flush_calls']);
        self::assertSame(1, $GLOBALS['__sse_flush_calls']);
    }

    public function testStreamFlushesInitPlayersAndHeartbeatChunks(): void
    {
        $GLOBALS['__sse_connection_aborted_false_loops'] = 1;
        $this->gameRepository->method('findStatus')->willReturn(GameStatus::Lobby);
        $this->gamePlayersRepository->method('findPlayersWithUserInfo')
            ->willReturn([['id' => 1, 'name' => 'u1', 'position' => 1]]);

        $this->runStream($this->service->createPlayerStream(7)->getCallback());

        self::assertSame(3, $GLOBALS['__sse_ob_flush_calls']);
        self::assertSame(3, $GLOBALS['__sse_flush_calls']);
    }

    private function runStream(?callable $callback): string
    {
        self::assertNotNull($callback);
        ob_start();
        $callback();

        return (string) ob_get_clean();
    }

    /**
     * @return list<mixed>
     */
    private function playersEvents(string $output): array
    {
        preg_match_all('/^event: players\ndata: (.+)$/m', $output, $matches);

        return array_map(static fn (string $json): mixed => json_decode($json, true), $matches[1]);
    }

    private function lastClockReading(): float
    {
        $tick = $GLOBALS['__sse_microtime_tick'] ?? null;
        $start = $GLOBALS['__sse_microtime_start'] ?? null;
        $step = $GLOBALS['__sse_microtime_step'] ?? null;
        self::assertIsInt($tick);
        self::assertIsFloat($start);
        self::assertIsFloat($step);

        return $start + ($tick - 1) * $step;
    }
}
