<?php

namespace Wallabag\Event\Subscriber;

use FOS\UserBundle\Model\UserInterface;
use FOS\UserBundle\Security\UserProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;

/**
 * Sign-in through a trusted reverse proxy.
 *
 * The "main" firewall signs in the user whose username or email is in the
 * SERVER_KEY server variable (remote_user listener). This subscriber is the
 * only thing that sets that variable: it copies the configured request header
 * into it when the request comes straight from one of the trusted proxies and
 * names an existing, enabled account, and clears it otherwise. It runs before
 * the firewall.
 */
class RemoteUserSubscriber implements EventSubscriberInterface
{
    public const SERVER_KEY = 'WALLABAG_REMOTE_USER';

    private readonly string $header;

    /** @var list<string> */
    private readonly array $trustedProxies;

    /**
     * @param string        $remoteUserHeader         Request header holding the username or email, empty to disable
     * @param array<string> $remoteUserTrustedProxies IP addresses or CIDR ranges allowed to send that header
     */
    public function __construct(
        string $remoteUserHeader,
        array $remoteUserTrustedProxies,
        private readonly UserProvider $userProvider,
        private readonly LoggerInterface $logger,
    ) {
        $this->header = trim($remoteUserHeader);
        $this->trustedProxies = array_values(array_filter(
            array_map(static fn ($proxy): string => trim((string) $proxy), $remoteUserTrustedProxies),
            static fn (string $proxy): bool => '' !== $proxy,
        ));
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // The firewall listens at priority 8.
            KernelEvents::REQUEST => ['onKernelRequest', 9],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $request->server->remove(self::SERVER_KEY);

        if ('' === $this->header || !$request->headers->has($this->header)) {
            return;
        }

        $remoteAddress = $request->server->get('REMOTE_ADDR');

        if (!\is_string($remoteAddress) || [] === $this->trustedProxies || !IpUtils::checkIp($remoteAddress, $this->trustedProxies)) {
            $this->logger->warning('Ignored the remote user header from an untrusted address.', [
                'header' => $this->header,
                'remote_address' => $remoteAddress,
            ]);

            return;
        }

        $identifier = trim((string) $request->headers->get($this->header));

        if ('' !== $identifier && $this->isEnabledAccount($identifier)) {
            $request->server->set(self::SERVER_KEY, $identifier);
        }
    }

    private function isEnabledAccount(string $identifier): bool
    {
        try {
            $user = $this->userProvider->loadUserByIdentifier($identifier);
        } catch (UserNotFoundException) {
            $this->logger->info('No account matches the remote user header.', ['user' => $identifier]);

            return false;
        }

        if ($user instanceof UserInterface && !$user->isEnabled()) {
            $this->logger->info('Refused the remote user header for a disabled account.', ['user' => $identifier]);

            return false;
        }

        return true;
    }
}
