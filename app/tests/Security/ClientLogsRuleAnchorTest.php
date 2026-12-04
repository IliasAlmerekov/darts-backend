<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Tests\Support\PayloadCode\PayloadCodeKernel;
use Override;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The PUBLIC_ACCESS rule for /api/client-logs is anchored: a routed path with an extra segment
 * still falls through to the `^/api` rule and gets 401 (SECURITY.md, Access control).
 */
final class ClientLogsRuleAnchorTest extends WebTestCase
{
    /**
     * @param array<mixed> $options
     */
    #[Override]
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new PayloadCodeKernel('test', true);
    }

    public function testPathWithExtraSegmentIsNotPublic(): void
    {
        $client = self::createClient();

        $client->request('POST', PayloadCodeKernel::NEXT_TO_CLIENT_LOGS_PATH, [], [], ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
    }
}
