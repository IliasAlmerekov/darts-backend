<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\RegistrationController;
use App\Dto\RegistrationRequest;
use App\Entity\User;
use App\Service\Registration\RegistrationServiceInterface;
use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;

/**
 * The controller registers the player and logs them in. Mapping, validation errors,
 * malformed JSON, the rate limit and the login body are covered through the kernel in
 * RegistrationEndpointTest.
 */
final class RegistrationControllerTest extends TestCase
{
    public function testRegisterLogsTheNewPlayerInAndAnswers201(): void
    {
        $payload = $this->payload();
        $user = new User();
        $service = $this->createMock(RegistrationServiceInterface::class);
        $service->expects(self::once())
            ->method('register')
            ->with(self::identicalTo($payload))
            ->willReturn($user);

        $loginResponse = new JsonResponse(['success' => true]);
        $security = $this->createMock(Security::class);
        $security->expects(self::once())
            ->method('login')
            ->with(
                self::identicalTo($user),
                'form_login',
                'main',
                self::callback(static fn (array $badges): bool => 1 === count($badges) && $badges[0] instanceof RememberMeBadge),
            )
            ->willReturn($loginResponse);

        $response = new RegistrationController()->register($payload, $service, $security);

        self::assertSame($loginResponse, $response);
        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testRegisterFailsWhenTheLoginReturnsNoResponse(): void
    {
        $service = self::createStub(RegistrationServiceInterface::class);
        $service->method('register')->willReturn(new User());
        $security = self::createStub(Security::class);
        $security->method('login')->willReturn(null);

        $this->expectException(LogicException::class);

        new RegistrationController()->register($this->payload(), $service, $security);
    }

    private function payload(): RegistrationRequest
    {
        $payload = new RegistrationRequest();
        $payload->username = 'new';
        $payload->email = 'new@db-n.com';
        $payload->plainPassword = 'password';

        return $payload;
    }
}
