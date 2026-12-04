<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Tests\Support\SameOriginLogin;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;

/**
 * The failure handler logs on the security channel, which prod ships to stderr at warning level.
 */
final class LoginLoggerWiringTest extends WebTestCase
{
    public function testFailedLoginIsLoggedOnTheSecurityChannel(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $logger = self::getContainer()->get('monolog.logger.security');
        $handler = new TestHandler();
        $logger->pushHandler($handler);

        SameOriginLogin::post($client, 'nobody@example.invalid', 'x', ['REMOTE_ADDR' => '203.0.113.41']);

        $records = array_values(array_filter($handler->getRecords(), static fn (LogRecord $record): bool => 'Login failed.' === $record->message));
        self::assertCount(1, $records);
        self::assertSame('security', $records[0]->channel);
        self::assertArrayHasKey('previous_class', $records[0]->context);
        self::assertSame(UserNotFoundException::class, $records[0]->context['previous_class']);
    }
}
