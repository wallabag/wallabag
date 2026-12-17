<?php

namespace Wallabag\Security;

use FOS\OAuthServerBundle\Storage\OAuthStorage as BaseOAuthStorage;
use OAuth2\Model\IOAuth2Client;
use Symfony\Component\PasswordHasher\LegacyPasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Wallabag\Entity\User;

/**
 * Passes the user salt to the password hasher, as the parent class ignores it.
 */
class OAuthStorage extends BaseOAuthStorage
{
    public function checkUserCredentials(IOAuth2Client $client, $username, $password): array|false
    {
        try {
            $user = $this->userProvider->loadUserByIdentifier($username);
        } catch (AuthenticationException) {
            return false;
        }

        if (!$user instanceof User) {
            return false;
        }

        $hasher = $this->passwordHasherFactory->getPasswordHasher($user);

        $isValid = $hasher instanceof LegacyPasswordHasherInterface
            ? $hasher->verify($user->getPassword(), $password, $user->getSalt())
            : $hasher->verify($user->getPassword(), $password);

        return $isValid ? ['data' => $user] : false;
    }
}
