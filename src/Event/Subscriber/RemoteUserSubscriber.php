<?php

namespace Wallabag\Event\Subscriber;

use FOS\UserBundle\Model\UserInterface;
use FOS\UserBundle\Model\UserManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sign-in through a trusted reverse proxy.
 *
 * The "main" firewall signs in the user whose username is in the
 * SERVER_KEY server variable (remote_user listener). This subscriber is the
 * only thing that sets that variable: it looks up the account named by the
 * configured request header when the request comes straight from one of the
 * trusted proxies, and puts its username in the variable. It clears the
 * variable otherwise. It runs before the firewall.
 */
class RemoteUserSubscriber implements EventSubscriberInterface
{
    public const SERVER_KEY = 'WALLABAG_REMOTE_USER';

    private readonly string $header;

    /** @var list<string> */
    private readonly array $trustedProxies;

    /**
     * @param string        $remoteUserHeader         Request header holding the username, empty to disable
     * @param array<string> $remoteUserTrustedProxies IP addresses or CIDR ranges allowed to send that header
     */
    public function __construct(
        string $remoteUserHeader,
        array $remoteUserTrustedProxies,
        private readonly UserManagerInterface $userManager,
        private readonly FirewallMap $firewallMap,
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

        if ($this->isOutsideMainFirewall($request)) {
            return;
        }

        $username = trim((string) $request->headers->get($this->header));

        if ('' === $username) {
            return;
        }

        $user = $this->resolveUser($username);

        if (null === $user) {
            return;
        }

        $request->server->set(self::SERVER_KEY, $user->getUsername());
    }

    private function isOutsideMainFirewall(Request $request): bool
    {
        $firewall = $this->firewallMap->getFirewallConfig($request);

        return null === $firewall || 'main' !== $firewall->getName();
    }

    private function resolveUser(string $username): ?UserInterface
    {
        $user = $this->userManager->findUserByUsername($username);

        if (!$user instanceof UserInterface) {
            $this->logger->info('No account matches the remote user header.', ['user' => $username]);

            return null;
        }

        if (!$user->isEnabled()) {
            $this->logger->info('Refused the remote user header for a disabled account.', ['user' => $username]);

            return null;
        }

        return $user;
    }
}
