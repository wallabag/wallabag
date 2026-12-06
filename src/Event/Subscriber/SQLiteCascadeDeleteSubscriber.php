<?php

namespace Wallabag\Event\Subscriber;

use Doctrine\Common\EventSubscriber;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\Persistence\ManagerRegistry;
use Wallabag\Entity\Api\AccessToken;
use Wallabag\Entity\Api\AuthCode;
use Wallabag\Entity\Api\RefreshToken;
use Wallabag\Entity\Entry;
use Wallabag\Entity\User;

/**
 * Clean up associations when SQLite does not enforce foreign keys.
 * Foreign Key Support can be enabled by running `PRAGMA foreign_keys = ON;` at runtime (AT RUNTIME !).
 * But it needs a compilation flag that not all SQLite instance has ...
 *
 * @see https://www.sqlite.org/foreignkeys.html#fk_enable
 */
class SQLiteCascadeDeleteSubscriber implements EventSubscriber
{
    public function __construct(
        private readonly ManagerRegistry $doctrine,
    ) {
    }

    public function getSubscribedEvents(): array
    {
        return [
            'preRemove',
        ];
    }

    /**
     * We removed everything related to the upcoming removed entry because SQLite can't handle it on it own.
     * We do it in the preRemove, because we can't retrieve tags in the postRemove (because the entry id is gone).
     */
    public function preRemove(PreRemoveEventArgs $args): void
    {
        $entity = $args->getObject();

        if (!$this->doctrine->getConnection()->getDatabasePlatform() instanceof SqlitePlatform) {
            return;
        }

        $em = $this->doctrine->getManager();

        if ($entity instanceof User) {
            foreach ([AccessToken::class, RefreshToken::class, AuthCode::class] as $tokenClass) {
                foreach ($em->getRepository($tokenClass)->findBy(['user' => $entity]) as $token) {
                    $em->remove($token);
                }
            }

            return;
        }

        if (!$entity instanceof Entry) {
            return;
        }

        if (null !== $entity->getTags()) {
            foreach ($entity->getTags() as $tag) {
                $entity->removeTag($tag);
            }
        }

        if (null !== $entity->getAnnotations()) {
            foreach ($entity->getAnnotations() as $annotation) {
                $em->remove($annotation);
            }
        }

        $em->flush();
    }
}
