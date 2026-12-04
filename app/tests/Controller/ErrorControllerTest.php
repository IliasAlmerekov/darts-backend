<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\ErrorController;
use App\Enum\GameStatus;
use App\Exception\Game\GameIdMissingException;
use App\Exception\Game\GamePlayerNotActiveException;
use App\Exception\Game\GameRoomFullException;
use App\Exception\Game\GameStartNotAllowedException;
use App\Exception\Game\InvalidPlayerOrderException;
use App\Exception\Game\InvalidThrowException;
use App\Exception\Game\PlayerAlreadyThrewThreeTimesException;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\RetryableException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validation;

final class ErrorControllerTest extends TestCase
{
    public function testRendersApiExceptionAsJson(): void
    {
        $controller = new ErrorController();
        $response = $controller->show(new PlayerAlreadyThrewThreeTimesException());

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());

        $data = json_decode((string) $response->getContent(), true);
        self::assertIsArray($data);
        self::assertFalse($data['success'] ?? null);
        self::assertSame('GAME_PLAYER_THROWS_LIMIT_REACHED', $data['error'] ?? null);
    }

    public function testRendersGameIdMissingExceptionAsJson(): void
    {
        $controller = new ErrorController();
        $response = $controller->show(new GameIdMissingException());

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());

        $data = json_decode((string) $response->getContent(), true);
        self::assertIsArray($data);
        self::assertSame('GAME_ID_MISSING', $data['error'] ?? null);
    }

    public function testRendersGameRoomFullExceptionAsJson(): void
    {
        $controller = new ErrorController();
        $response = $controller->show(new GameRoomFullException(10));

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());

        $data = json_decode((string) $response->getContent(), true);
        self::assertIsArray($data);
        self::assertSame('GAME_ROOM_FULL', $data['error'] ?? null);
        self::assertSame(
            'The room is already full (10 players). Please wait for an available spot.',
            $data['message'] ?? null
        );
    }

    public function testRendersGamePlayerNotActiveExceptionAsJson(): void
    {
        $controller = new ErrorController();
        $response = $controller->show(new GamePlayerNotActiveException(2, 1));

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());

        $data = json_decode((string) $response->getContent(), true);
        self::assertIsArray($data);
        self::assertSame('GAME_PLAYER_NOT_ACTIVE', $data['error'] ?? null);
    }

    public function testRendersInvalidThrowExceptionAsJson(): void
    {
        $controller = new ErrorController();
        $response = $controller->show(new InvalidThrowException('Invalid throw'));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());

        $data = json_decode((string) $response->getContent(), true);
        self::assertIsArray($data);
        self::assertSame('GAME_INVALID_THROW', $data['error'] ?? null);
    }

    public function testRendersInvalidPlayerOrderExceptionAsJson(): void
    {
        $controller = new ErrorController();
        $response = $controller->show(new InvalidPlayerOrderException('Invalid order'));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());

        $data = json_decode((string) $response->getContent(), true);
        self::assertIsArray($data);
        self::assertSame('GAME_INVALID_PLAYER_ORDER', $data['error'] ?? null);
    }

    public function testRendersGameStartNotAllowedExceptionAsJson(): void
    {
        $controller = new ErrorController();
        $response = $controller->show(new GameStartNotAllowedException(GameStatus::Started));

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());

        $data = json_decode((string) $response->getContent(), true);
        self::assertIsArray($data);
        self::assertSame('GAME_START_NOT_ALLOWED', $data['error'] ?? null);
    }

    public function testRendersNotFoundAsJson(): void
    {
        $controller = new ErrorController();
        $response = $controller->show(new NotFoundHttpException());

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());

        $data = json_decode((string) $response->getContent(), true);
        self::assertIsArray($data);
        self::assertSame('NOT_FOUND', $data['error'] ?? null);
    }

    public function testRendersGenericExceptionAsInternalServerError(): void
    {
        $controller = new ErrorController();
        $response = $controller->show(new RuntimeException('boom'));

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());

        $data = json_decode((string) $response->getContent(), true);
        self::assertIsArray($data);
        self::assertSame('INTERNAL_SERVER_ERROR', $data['error'] ?? null);
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function unnamedStatuses(): iterable
    {
        yield '413' => [Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'REQUEST_REJECTED', 'Content Too Large'];
        yield '503' => [Response::HTTP_SERVICE_UNAVAILABLE, 'INTERNAL_SERVER_ERROR', 'Service Unavailable'];
    }

    #[DataProvider('unnamedStatuses')]
    public function testRendersAnUnnamedStatusWithItsCatchAllCode(int $status, string $error, string $message): void
    {
        $response = new ErrorController()->show(new HttpException($status));

        self::assertSame($status, $response->getStatusCode());
        self::assertSame(['success' => false, 'error' => $error, 'message' => $message], json_decode((string) $response->getContent(), true));
    }

    /**
     * @return iterable<string, array{RetryableException}>
     */
    public static function retryableExceptions(): iterable
    {
        yield 'deadlock' => [new DeadlockException(PdoDriverException::new(new PDOException('Deadlock found when trying to get lock')), null)];
        yield 'lock wait timeout' => [new LockWaitTimeoutException(PdoDriverException::new(new PDOException('Lock wait timeout exceeded')), null)];
    }

    #[DataProvider('retryableExceptions')]
    public function testRendersARolledBackTransactionAsConcurrentChange(RetryableException $exception): void
    {
        $response = new ErrorController()->show($exception);

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame(
            [
                'success' => false,
                'error' => 'CONCURRENT_CHANGE',
                'message' => 'A concurrent request changed the same data. Retry the request.',
            ],
            json_decode((string) $response->getContent(), true),
        );
    }

    public function testRendersAPayloadCodeAndAClassLevelViolation(): void
    {
        $value = ['email' => 'nope'];
        $violations = Validation::createValidator()->validate($value, [
            new Assert\Collection(['email' => new Assert\Email(payload: ['code' => 'EMAIL_DOMAIN_NOT_ALLOWED'])]),
            new Assert\Expression('false', message: 'The body is inconsistent.'),
        ]);
        $exception = new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, 'joined messages', new ValidationFailedException($value, $violations));

        $response = new ErrorController()->show($exception);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertSame(
            [
                'success' => false,
                'error' => 'REQUEST_VALIDATION_FAILED',
                'message' => 'The request body failed validation.',
                'violations' => [
                    ['field' => '[email]', 'code' => 'EMAIL_DOMAIN_NOT_ALLOWED', 'message' => 'This value is not a valid email address.'],
                    ['field' => '', 'code' => 'INVALID', 'message' => 'The body is inconsistent.'],
                ],
            ],
            json_decode((string) $response->getContent(), true),
        );
    }
}
