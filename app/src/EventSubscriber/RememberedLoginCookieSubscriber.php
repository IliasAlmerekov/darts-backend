<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Override;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Gives the reissued remember-me cookie a fresh lifetime, so 7 days count from the last visit.
 *
 * Symfony's persistent handler keeps the cookie's expiry at the previous visit plus the
 * lifetime, while the token row in the database already slides. Without this the browser
 * drops the cookie earlier than the server would reject it.
 */
final readonly class RememberedLoginCookieSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private string $cookieName,
        private int $lifetime,
    ) {
    }

    /**
     * @return array<string, array{string, int}>
     */
    #[Override]
    public static function getSubscribedEvents(): array
    {
        // After the security ResponseListener (priority 0) has attached the cookie.
        return [KernelEvents::RESPONSE => ['onKernelResponse', -10]];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $headers = $event->getResponse()->headers;
        foreach ($headers->getCookies() as $cookie) {
            if ($cookie->getName() !== $this->cookieName || null === $cookie->getValue()) {
                continue;
            }

            $headers->setCookie($this->withFreshLifetime($cookie));
        }
    }

    private function withFreshLifetime(Cookie $cookie): Cookie
    {
        return $cookie->withExpires(time() + $this->lifetime);
    }
}
