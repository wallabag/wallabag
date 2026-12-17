<?php

use BabDev\PagerfantaBundle\BabDevPagerfantaBundle;
use Bazinga\Bundle\HateoasBundle\BazingaHateoasBundle;
use Craue\ConfigBundle\CraueConfigBundle;
use DAMA\DoctrineTestBundle\DAMADoctrineTestBundle;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\Bundle\FixturesBundle\DoctrineFixturesBundle;
use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use FOS\JsRoutingBundle\FOSJsRoutingBundle;
use FOS\OAuthServerBundle\FOSOAuthServerBundle;
use FOS\RestBundle\FOSRestBundle;
use FOS\UserBundle\FOSUserBundle;
use Gregwar\CaptchaBundle\GregwarCaptchaBundle;
use JMS\SerializerBundle\JMSSerializerBundle;
use Knp\Bundle\MenuBundle\KnpMenuBundle;
use Nelmio\ApiDocBundle\NelmioApiDocBundle;
use Nelmio\CorsBundle\NelmioCorsBundle;
use OldSound\RabbitMqBundle\OldSoundRabbitMqBundle;
use Scheb\TwoFactorBundle\SchebTwoFactorBundle;
use Sensio\Bundle\FrameworkExtraBundle\SensioFrameworkExtraBundle;
use Sentry\SentryBundle\SentryBundle;
use Spiriit\Bundle\FormFilterBundle\SpiriitFormFilterBundle;
use Stof\DoctrineExtensionsBundle\StofDoctrineExtensionsBundle;
use Symfony\Bundle\DebugBundle\DebugBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\MakerBundle\MakerBundle;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Bundle\WebProfilerBundle\WebProfilerBundle;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\WebpackEncoreBundle\WebpackEncoreBundle;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;
use Wallabag\DependencyInjection\Compiler\ArticleReportingUrlPass;
use Wallabag\DependencyInjection\Compiler\RemoveSessionSchemaListenerPass;
use Wallabag\Import\ImportCompilerPass;

class AppKernel extends Kernel
{
    public function registerBundles(): iterable
    {
        $bundles = [
            new FrameworkBundle(),
            new SecurityBundle(),
            new TwigBundle(),
            new KnpMenuBundle(),
            new MonologBundle(),
            new DoctrineBundle(),
            new SensioFrameworkExtraBundle(),
            new FOSRestBundle(),
            new FOSUserBundle(),
            new GregwarCaptchaBundle(),
            new JMSSerializerBundle(),
            new NelmioApiDocBundle(),
            new NelmioCorsBundle(),
            new BazingaHateoasBundle(),
            new SpiriitFormFilterBundle(),
            new FOSOAuthServerBundle(),
            new StofDoctrineExtensionsBundle(),
            new SchebTwoFactorBundle(),
            new DoctrineMigrationsBundle(),
            new CraueConfigBundle(),
            new BabDevPagerfantaBundle(),
            new FOSJsRoutingBundle(),
            new OldSoundRabbitMqBundle(),
            new SentryBundle(),
            new TwigExtraBundle(),
            new WebpackEncoreBundle(),
        ];

        if (in_array($this->getEnvironment(), ['dev', 'test'], true)) {
            $bundles[] = new DebugBundle();
            $bundles[] = new WebProfilerBundle();
            $bundles[] = new DoctrineFixturesBundle();

            if ('test' === $this->getEnvironment()) {
                $bundles[] = new DAMADoctrineTestBundle();
            }

            if ('dev' === $this->getEnvironment()) {
                $bundles[] = new MakerBundle();
            }
        }

        return $bundles;
    }

    public function getCacheDir(): string
    {
        return dirname(__DIR__) . '/var/cache/' . $this->getEnvironment();
    }

    public function getLogDir(): string
    {
        return dirname(__DIR__) . '/var/logs';
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(function (ContainerBuilder $container): void {
            // $container->setParameter('container.autowiring.strict_mode', true);
            // $container->setParameter('container.dumper.inline_class_loader', true);
            $container->addObjectResource($this);
        });

        if (null !== $this->getLegacyParametersPath()) {
            $this->triggerLegacyParametersDeprecationIfNeeded();
        }

        $loader->load($this->getProjectDir() . '/app/config/config_' . $this->getEnvironment() . '.yml');

        if ('dev' === $this->getEnvironment()) {
            $loader->load($this->getProjectDir() . '/app/config/services_dev.yml');
        }
    }

    protected function initializeContainer(): void
    {
        $legacyParametersPath = $this->getLegacyParametersPath();

        if (null !== $legacyParametersPath) {
            $container = new ContainerBuilder(new ParameterBag(array_filter($this->getKernelParameters(), static fn ($value): bool => !is_string($value) || !str_contains($value, '%env('))));
            (new YamlFileLoader($container, new FileLocator()))->load($legacyParametersPath);
            $container->getParameterBag()->resolve();
            $this->overrideEnvVars($this->getLegacyEnvVars($container));
        }

        parent::initializeContainer();
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new ImportCompilerPass());
        $container->addCompilerPass(new ArticleReportingUrlPass());
        $container->addCompilerPass(new RemoveSessionSchemaListenerPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
    }

    private function triggerLegacyParametersDeprecationIfNeeded(): void
    {
        trigger_deprecation(
            'wallabag/wallabag',
            '2.x',
            'Loading configuration from "app/config/parameters.yml" is deprecated and will be removed in wallabag 3.0. Configure wallabag with environment variables instead.',
        );
    }

    private function getLegacyParametersPath(): ?string
    {
        $legacyParametersPath = $this->getProjectDir() . '/app/config/parameters.yml';

        if ('prod' !== $this->getEnvironment() || !is_file($legacyParametersPath)) {
            return null;
        }

        return $legacyParametersPath;
    }

    /**
     * @param array<string, string> $envVars
     */
    private function overrideEnvVars(array $envVars): void
    {
        $dotenvVars = explode(',', $_SERVER['SYMFONY_DOTENV_VARS'] ?? $_ENV['SYMFONY_DOTENV_VARS'] ?? '');

        foreach ($envVars as $name => $value) {
            $isRealEnvVar = (isset($_SERVER[$name]) || isset($_ENV[$name]) || false !== getenv($name)) && !in_array($name, $dotenvVars, true);

            if (!$isRealEnvVar) {
                $_SERVER[$name] = $_ENV[$name] = $value;
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private function getLegacyEnvVars(ContainerBuilder $container): array
    {
        return array_merge($this->getLegacySimpleEnvVars($container), [
            'DATABASE_URL' => $this->getLegacyDatabaseUrl($container),
            'REDIS_URL' => $this->getLegacyRedisUrl($container),
            'RABBITMQ_URL' => $this->getLegacyRabbitMqUrl($container),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function getLegacySimpleEnvVars(ContainerBuilder $container): array
    {
        $envVars = [];

        if ($container->hasParameter('secret')) {
            $envVars['APP_SECRET'] = (string) $container->getParameter('secret');
        }

        if ($container->hasParameter('locale')) {
            $envVars['DEFAULT_LOCALE'] = (string) $container->getParameter('locale');
        }

        if ($container->hasParameter('domain_name')) {
            $envVars['WALLABAG_BASE_URL'] = (string) $container->getParameter('domain_name');
        }

        if ($container->hasParameter('mailer_dsn')) {
            $envVars['MAILER_DSN'] = (string) $container->getParameter('mailer_dsn');
        }

        if ($container->hasParameter('fosuser_registration')) {
            $envVars['WALLABAG_REGISTRATION_ENABLED'] = (bool) $container->getParameter('fosuser_registration') ? '1' : '0';
        }

        if ($container->hasParameter('fosuser_confirmation')) {
            $envVars['WALLABAG_CONFIRMATION_ENABLED'] = (bool) $container->getParameter('fosuser_confirmation') ? '1' : '0';
        }

        if ($container->hasParameter('from_email')) {
            $envVars['WALLABAG_FROM_EMAIL'] = (string) $container->getParameter('from_email');
        }

        if ($container->hasParameter('server_name')) {
            $envVars['WALLABAG_SERVER_NAME'] = (string) $container->getParameter('server_name');
        }

        if ($container->hasParameter('twofactor_sender')) {
            $envVars['WALLABAG_TWOFACTOR_SENDER'] = (string) $container->getParameter('twofactor_sender');
        }

        if ($container->hasParameter('rabbitmq_prefetch_count')) {
            $envVars['WALLABAG_RABBITMQ_PREFETCH_COUNT'] = (string) $container->getParameter('rabbitmq_prefetch_count');
        }

        if ($container->hasParameter('sentry_dsn')) {
            $envVars['SENTRY_DSN'] = (string) $container->getParameter('sentry_dsn');
        }

        if ($container->hasParameter('wallabag_user_agent')) {
            $envVars['WALLABAG_USER_AGENT'] = (string) $container->getParameter('wallabag_user_agent');
        }

        if ($container->hasParameter('fos_oauth_server_access_token_lifetime')) {
            $envVars['WALLABAG_OAUTH_ACCESS_TOKEN_LIFETIME'] = (string) $container->getParameter('fos_oauth_server_access_token_lifetime');
        }

        if ($container->hasParameter('fos_oauth_server_refresh_token_lifetime')) {
            $envVars['WALLABAG_OAUTH_REFRESH_TOKEN_LIFETIME'] = (string) $container->getParameter('fos_oauth_server_refresh_token_lifetime');
        }

        if ($container->hasParameter('database_table_prefix')) {
            $envVars['WALLABAG_TABLE_PREFIX'] = (string) $container->getParameter('database_table_prefix');
        }

        return $envVars;
    }

    private function getLegacyDatabaseUrl(ContainerBuilder $container): string
    {
        $databaseParameters = $this->normalizeLegacyDatabaseParameters($container);

        if ('sqlite' === $databaseParameters['scheme']) {
            return 'sqlite:///' . ('' !== $databaseParameters['path'] ? $databaseParameters['path'] : $databaseParameters['name']);
        }

        $url = $databaseParameters['scheme'] . '://';

        if ('' !== $databaseParameters['user'] || '' !== $databaseParameters['password']) {
            $url .= rawurlencode($databaseParameters['user']);

            if ('' !== $databaseParameters['password']) {
                $url .= ':' . rawurlencode($databaseParameters['password']);
            }

            $url .= '@';
        }

        $url .= $databaseParameters['host'];

        if ('' !== $databaseParameters['port']) {
            $url .= ':' . $databaseParameters['port'];
        }

        $url .= '/' . $databaseParameters['name'];

        $query = [];

        if ('' !== $databaseParameters['socket']) {
            $query['unix_socket'] = $databaseParameters['socket'];
        }

        if ('' !== $databaseParameters['charset']) {
            $query['charset'] = $databaseParameters['charset'];
        }

        if ([] !== $query) {
            $url .= '?' . http_build_query($query, '', '&', \PHP_QUERY_RFC3986);
        }

        return $url;
    }

    private function normalizeLegacyDatabaseParameters(ContainerBuilder $container): array
    {
        $scheme = match ($container->getParameter('database_driver')) {
            'pdo_mysql' => 'mysql',
            'pdo_pgsql' => 'postgresql',
            'pdo_sqlite' => 'sqlite',
            default => throw new RuntimeException('Unsupported database driver: ' . $container->getParameter('database_driver')),
        };

        return [
            'scheme' => $scheme,
            'host' => (string) $container->getParameter('database_host'),
            'port' => (string) $container->getParameter('database_port'),
            'name' => (string) $container->getParameter('database_name'),
            'user' => (string) $container->getParameter('database_user'),
            'password' => (string) $container->getParameter('database_password'),
            'path' => (string) $container->getParameter('database_path'),
            'socket' => (string) $container->getParameter('database_socket'),
            'charset' => (string) $container->getParameter('database_charset'),
        ];
    }

    private function getLegacyRedisUrl(ContainerBuilder $container): string
    {
        $scheme = (string) $container->getParameter('redis_scheme');
        $host = (string) $container->getParameter('redis_host');
        $port = (string) $container->getParameter('redis_port');
        $path = (string) $container->getParameter('redis_path');
        $password = (string) $container->getParameter('redis_password');

        if ('unix' === $scheme) {
            $url = 'unix://' . $path;

            if ('' !== $password) {
                $url .= '?password=' . rawurlencode($password);
            }

            return $url;
        }

        $url = $scheme . '://' . $host;

        if ('' !== $port) {
            $url .= ':' . $port;
        }

        if ('' !== $path) {
            $url .= '/' . ltrim($path, '/');
        }

        // Predis decodes the password query parameter, but not an encoded password in the userinfo part
        if ('' !== $password) {
            $url .= '?password=' . rawurlencode($password);
        }

        return $url;
    }

    private function getLegacyRabbitMqUrl(ContainerBuilder $container): string
    {
        $host = (string) $container->getParameter('rabbitmq_host');
        $port = (string) $container->getParameter('rabbitmq_port');
        $user = (string) $container->getParameter('rabbitmq_user');
        $password = (string) $container->getParameter('rabbitmq_password');

        $url = 'amqp://';

        if ('' !== $user || '' !== $password) {
            $url .= rawurlencode($user);

            if ('' !== $password) {
                $url .= ':' . rawurlencode($password);
            }

            $url .= '@';
        }

        $url .= $host;

        if ('' !== $port) {
            $url .= ':' . $port;
        }

        return $url;
    }
}
