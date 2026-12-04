<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\Entity\User;
use App\EventSubscriber\RememberedLoginRefreshSubscriber;
use App\Security\RememberedLoginPolicy;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;
use Symfony\Component\Security\Http\RememberMe\RememberMeHandlerInterface;

/**
 * Which session logins refresh the remember-me cookie. The end-to-end refresh is covered by
 * App\Tests\Security\RememberedLoginTest; these cases reach states a request there cannot.
 */
final class RememberedLoginRefreshSubscriberTest extends TestCase
{
    private const string COOKIE_NAME = 'REMEMBERME';

    public function testSessionPlayerRefreshesTheirCookie(): void
    {
        $player = $this->user('player', ['ROLE_PLAYER']);
        $handler = $this->createMock(RememberMeHandlerInterface::class);
        $handler->expects(self::once())
            ->method('consumeRememberMeCookie')
            ->with(self::callback(static fn (RememberMeDetails $details): bool => 'player@test.dev' === $details->getUserIdentifier()))
            ->willReturn($player);

        $this->dispatch(new UsernamePasswordToken($player, 'main', $player->getRoles()), $handler, 'player@test.dev');
    }

    public function testSessionAdminWithACookieLeavesItAlone(): void
    {
        $admin = $this->user('admin', ['ROLE_ADMIN']);
        $handler = $this->createMock(RememberMeHandlerInterface::class);
        $handler->expects(self::never())->method('consumeRememberMeCookie');

        $this->dispatch(new UsernamePasswordToken($admin, 'main', $admin->getRoles()), $handler, 'admin@test.dev');
    }

    public function testTokenWithoutAUserLeavesTheCookieAlone(): void
    {
        $handler = $this->createMock(RememberMeHandlerInterface::class);
        $handler->expects(self::never())->method('consumeRememberMeCookie');

        $this->dispatch(new NullToken(), $handler, 'player@test.dev');
    }

    public function testRejectedCookieIsClearedAndLoggedAtWarningWithoutFailing(): void
    {
        $player = $this->user('player', ['ROLE_PLAYER']);
        $handler = $this->createMock(RememberMeHandlerInterface::class);
        $handler->expects(self::once())
            ->method('consumeRememberMeCookie')
            ->willThrowException(new AuthenticationException('stale'));
        $handler->expects(self::once())->method('clearRememberMeCookie');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with('Skipped remember-me refresh for rejected cookie.', ['exception' => AuthenticationException::class]);

        $this->dispatch(new UsernamePasswordToken($player, 'main', $player->getRoles()), $handler, 'player@test.dev', $logger);
    }

    /**
     * @param list<string> $roles
     */
    private function user(string $username, array $roles): User
    {
        return new User()->setEmail($username.'@test.dev')->setUsername($username)->setRoles($roles);
    }

    private function dispatch(TokenInterface $token, RememberMeHandlerInterface $handler, string $cookieIdentifier, ?LoggerInterface $logger = null): void
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken($token);
        $cookie = new RememberMeDetails($cookieIdentifier, time() + 3600, 'series:value')->toString();
        $request = Request::create('/api/login/success', cookies: [self::COOKIE_NAME => $cookie]);
        $event = new ResponseEvent(self::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, new Response());

        new RememberedLoginRefreshSubscriber($tokenStorage, $handler, new RememberedLoginPolicy(), self::COOKIE_NAME, $logger ?? self::createStub(LoggerInterface::class))
            ->onKernelResponse($event);
    }
}
