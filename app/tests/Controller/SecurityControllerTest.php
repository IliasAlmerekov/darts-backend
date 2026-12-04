<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\SecurityController;
use App\Entity\User;
use App\Exception\Security\UserNotAuthenticatedException;
use Override;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

#[AllowMockObjectsWithoutExpectations]
final class SecurityControllerTest extends TestCase
{
    private SecurityController $controller;
    private ContainerInterface&MockObject $container;

    #[Override]
    protected function setUp(): void
    {
        $this->controller = new SecurityController();
        $this->container = $this->createMock(ContainerInterface::class);
        $this->controller->setContainer($this->container);
    }

    /**
     * Helper: User erstellen.
     *
     * @param list<string> $roles
     */
    private function createUser(
        int $id,
        string $username,
        string $email,
        array $roles = ['ROLE_USER']
    ): User {
        $user = new User()
            ->setUsername($username)
            ->setEmail($email)
            ->setRoles($roles);
        new ReflectionProperty(User::class, 'id')->setValue($user, $id);

        return $user;
    }

    /**
     * Helper: Erstellt TokenStorage mit User.
     */
    private function createTokenStorageWithUser(?User $user): TokenStorageInterface&MockObject
    {
        $tokenStorage = $this->createMock(TokenStorageInterface::class);

        if (!$user instanceof User) {
            $tokenStorage->method('getToken')->willReturn(null);
        } else {
            $token = $this->createMock(TokenInterface::class);
            $token->method('getUser')->willReturn($user);
            $tokenStorage->method('getToken')->willReturn($token);
        }

        return $tokenStorage;
    }

    /**
     * Test: Login - User ist bereits eingeloggt -> Returns JSON with success.
     */
    public function testLoginRedirectsWhenUserAlreadyLoggedIn(): void
    {
        $user = $this->createUser(1, 'testuser', 'testuser@example.com');
        $tokenStorage = $this->createTokenStorageWithUser($user);

        // Container Konfiguration
        $this->container->method('has')->willReturnCallback(fn (string $service): bool => 'security.token_storage' === $service);

        $this->container->method('get')->willReturnCallback(fn (string $service): TokenStorageInterface&MockObject => match ($service) {
            'security.token_storage' => $tokenStorage,
            default => throw new RuntimeException("Service $service not found")
        });

        $response = $this->controller->login();

        self::assertTrue($response['success']);
        self::assertEquals(1, $response['id']);
        self::assertEquals('testuser@example.com', $response['email']);
        self::assertEquals('testuser', $response['username']);
        self::assertEquals('/api/login/success', $response['redirect']);
    }

    /**
     * Test: Login - User nicht eingeloggt -> 401 AUTHENTICATION_REQUIRED.
     */
    public function testLoginThrowsNotAuthenticatedWhenUserNotLoggedIn(): void
    {
        $tokenStorage = $this->createTokenStorageWithUser(null);

        $this->container->method('has')->willReturnCallback(fn (string $service): bool => 'security.token_storage' === $service);

        $this->container->method('get')->willReturnCallback(fn (string $service): TokenStorageInterface&MockObject => match ($service) {
            'security.token_storage' => $tokenStorage,
            default => throw new RuntimeException("Service $service not found")
        });

        $this->expectException(UserNotAuthenticatedException::class);

        $this->controller->login();
    }
}
