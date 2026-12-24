<?php

declare(strict_types=1);

namespace Wallabag\Tests\Integration\Command;

use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Wallabag\Entity\Annotation;
use Wallabag\Entity\Api\Client;
use Wallabag\Entity\Config;
use Wallabag\Entity\Entry;
use Wallabag\Entity\User;
use Wallabag\Tests\Integration\WallabagKernelTestCase;

class DeleteUserCommandTest extends WallabagKernelTestCase
{
    public function testRunDeleteUserCommandWithoutUsername(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Not enough arguments');

        $application = $this->createApplication();

        $command = $application->find('wallabag:user:delete');

        $tester = new CommandTester($command);
        $tester->execute([]);
    }

    public function testRunDeleteUserCommandWithBadUsername(): void
    {
        $application = $this->createApplication();

        $command = $application->find('wallabag:user:delete');

        $tester = new CommandTester($command);
        $tester->execute([
            'username' => 'unknown',
        ], [
            'interactive' => false,
        ]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('User "unknown" not found', $tester->getDisplay());
    }

    public function testRunDeleteUserCommandNonInteractiveWithoutForce(): void
    {
        [$userId, $entryId] = $this->createUserWithEntry('wallace');

        $application = $this->createApplication();

        $command = $application->find('wallabag:user:delete');

        $tester = new CommandTester($command);
        $tester->execute([
            'username' => 'wallace',
        ], [
            'interactive' => false,
        ]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('User "wallace" has not been deleted.', $tester->getDisplay());

        $em = $this->getEntityManager();
        $em->clear();

        $this->assertNotNull($em->getRepository(User::class)->find($userId));
        $this->assertNotNull($em->getRepository(Entry::class)->find($entryId));
    }

    public function testRunDeleteUserCommandWithForce(): void
    {
        [$userId, $entryId] = $this->createUserWithEntry('wallace');

        $em = $this->getEntityManager();

        $user = $this->getUser('wallace');
        $entry = $em->getRepository(Entry::class)->find($entryId);
        \assert($entry instanceof Entry);

        $annotation = new Annotation($user);
        $annotation->setText('annotated');
        $annotation->setQuote('annotated');
        $annotation->setRanges([]);
        $annotation->setEntry($entry);
        $em->persist($annotation);

        $apiClient = new Client($user);
        $apiClient->setName('My app');
        $apiClient->setAllowedGrantTypes(['password', 'refresh_token']);
        $em->persist($apiClient);

        $em->flush();

        $configId = $user->getConfig()->getId();
        $annotationId = $annotation->getId();
        $apiClientId = $apiClient->getId();

        $em->clear();

        $application = $this->createApplication();

        $command = $application->find('wallabag:user:delete');

        $tester = new CommandTester($command);
        $tester->execute([
            'username' => 'wallace',
            '--force' => true,
        ], [
            'interactive' => false,
        ]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('User "wallace" deleted.', $tester->getDisplay());

        $em = $this->getEntityManager();
        $em->clear();

        $this->assertNull($em->getRepository(User::class)->find($userId));
        $this->assertNull($em->getRepository(Entry::class)->find($entryId));
        $this->assertNull($em->getRepository(Config::class)->find($configId));
        $this->assertNull($em->getRepository(Annotation::class)->find($annotationId));
        $this->assertNull($em->getRepository(Client::class)->find($apiClientId));
        $this->assertNotNull($em->getRepository(User::class)->findOneBy(['username' => 'admin']));
    }

    public function testRunDeleteUserCommandConfirmed(): void
    {
        [$userId] = $this->createUserWithEntry('wallace');

        $application = $this->createApplication();

        $command = $application->find('wallabag:user:delete');

        $tester = new CommandTester($command);
        $tester->setInputs(['yes']);
        $tester->execute([
            'username' => 'wallace',
        ]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('Are you sure you want to delete the user "wallace"', $tester->getDisplay());
        $this->assertStringContainsString('User "wallace" deleted.', $tester->getDisplay());

        $em = $this->getEntityManager();
        $em->clear();

        $this->assertNull($em->getRepository(User::class)->find($userId));
    }

    public function testRunDeleteUserCommandNotConfirmed(): void
    {
        [$userId, $entryId] = $this->createUserWithEntry('wallace');

        $application = $this->createApplication();

        $command = $application->find('wallabag:user:delete');

        $tester = new CommandTester($command);
        $tester->setInputs(['no']);
        $tester->execute([
            'username' => 'wallace',
        ]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('The user has not been deleted.', $tester->getDisplay());

        $em = $this->getEntityManager();
        $em->clear();

        $this->assertNotNull($em->getRepository(User::class)->find($userId));
        $this->assertNotNull($em->getRepository(Entry::class)->find($entryId));
    }

    public function testRunDeleteUserCommandForAdminWithoutForceAdmin(): void
    {
        [$userId] = $this->createUserWithEntry('wallace', ['ROLE_SUPER_ADMIN']);

        $application = $this->createApplication();

        $command = $application->find('wallabag:user:delete');

        $tester = new CommandTester($command);
        $tester->execute([
            'username' => 'wallace',
            '--force' => true,
        ], [
            'interactive' => false,
        ]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('User "wallace" is an admin', $tester->getDisplay());

        $em = $this->getEntityManager();
        $em->clear();

        $this->assertNotNull($em->getRepository(User::class)->find($userId));
    }

    public function testRunDeleteUserCommandForAdminWithForceAdmin(): void
    {
        [$userId] = $this->createUserWithEntry('wallace', ['ROLE_SUPER_ADMIN']);

        $application = $this->createApplication();

        $command = $application->find('wallabag:user:delete');

        $tester = new CommandTester($command);
        $tester->execute([
            'username' => 'wallace',
            '--force' => true,
            '--force-admin' => true,
        ], [
            'interactive' => false,
        ]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('User "wallace" deleted.', $tester->getDisplay());

        $em = $this->getEntityManager();
        $em->clear();

        $this->assertNull($em->getRepository(User::class)->find($userId));
    }

    public function testRunDeleteUserCommandForUserPromotedToAdminDuringConfirmation(): void
    {
        [$userId] = $this->createUserWithEntry('wallace');

        // load the user as a regular user, then promote it in the database only,
        // so the command starts with the roles it would still hold if the user
        // was promoted from the web interface while the confirmation was pending
        $this->getUser('wallace');

        $this->getEntityManager()->createQueryBuilder()
            ->update(User::class, 'u')
            ->set('u.roles', ':roles')
            ->where('u.id = :id')
            ->setParameter('roles', ['ROLE_SUPER_ADMIN'], 'array')
            ->setParameter('id', $userId)
            ->getQuery()
            ->execute();

        $application = $this->createApplication();

        $command = $application->find('wallabag:user:delete');

        $tester = new CommandTester($command);
        $tester->setInputs(['yes']);
        $tester->execute([
            'username' => 'wallace',
        ]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Are you sure you want to delete the user "wallace"', $tester->getDisplay());
        $this->assertStringContainsString('User "wallace" is now an admin', $tester->getDisplay());

        $em = $this->getEntityManager();
        $em->clear();

        $this->assertNotNull($em->getRepository(User::class)->find($userId));
    }

    /**
     * @param string[] $roles
     *
     * @return array{int, int} The ids of the created user and entry
     */
    private function createUserWithEntry(string $username, array $roles = []): array
    {
        $em = $this->getEntityManager();

        $user = new User();
        $user->setName('Wallace');
        $user->setEmail($username . '@wallabag.org');
        $user->setUsername($username);
        $user->setPlainPassword($username);
        $user->setEnabled(true);
        $user->setRoles($roles);
        $em->persist($user);

        $config = new Config($user);
        $config->setItemsPerPage(30);
        $config->setReadingSpeed(200);
        $config->setLanguage('en');
        $em->persist($config);

        $entry = new Entry($user);
        $entry->setUrl('https://www.example.org/article');
        $entry->setTitle('An article');
        $entry->setContent('');
        $em->persist($entry);

        $em->flush();
        $em->clear();

        return [$user->getId(), $entry->getId()];
    }
}
