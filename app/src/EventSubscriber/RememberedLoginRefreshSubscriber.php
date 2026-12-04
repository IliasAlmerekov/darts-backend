<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Security\RememberedLoginPolicy;
use Monolog\Attribute\WithMonologChannel;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;
use Symfony\Component\Security\Http\RememberMe\RememberMeHandlerInterface;
use Symfony\Component\Security\Http\RememberMe\ResponseListener;

/**
 * Keeps a player's remember-me token and cookie fresh while the PHP session is still valid.
 *
 * Symfony only refreshes the token when the remember-me authenticator restores a login.
 * A player whose session stays alive would otherwise never move `lastUsed` forward, and
 * would be logged out 7 days after the last restored login instead of the last visit.
 */
#[WithMonologChannel('security')]
final readonly class RememberedLoginRefreshSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private RememberMeHandlerInterface $rememberMeHandler,
        private RememberedLoginPolicy $policy,
        private string $cookieName,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, array{string, int}>
     */
    #[Override]
    public static function getSubscribedEvents(): array
    {
        // Before the security ResponseListener (priority 0) attaches the cookie.
        return [KernelEvents::RESPONSE => ['onKernelResponse', 10]];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $rawCookie = $request->cookies->get($this->cookieName);
        if (!$event->isMainRequest() || !is_string($rawCookie) || $request->attributes->has(ResponseListener::COOKIE_ATTR_NAME)) {
            return;
        }

        $token = $this->tokenStorage->getToken();
        $user = $token?->getUser();
        if (!$token instanceof TokenInterface || !$user instanceof UserInterface || !$this->policy->isRemembered($user)) {
            return;
        }

        try {
            $details = RememberMeDetails::fromRawCookie($rawCookie);
            if ($details->getUserIdentifier() === $user->getUserIdentifier()) {
                $this->rememberMeHandler->consumeRememberMeCookie($details);
            }
        } catch (AuthenticationException $exception) {
            // A stale or malformed cookie must not fail a request the session already authenticated;
            // clearing it stops subsequent requests from repeating the rejection and warning.
            $this->rememberMeHandler->clearRememberMeCookie();
            $this->logger->warning('Skipped remember-me refresh for rejected cookie.', [
                'exception' => $exception::class,
            ]);
        }
    }
}
