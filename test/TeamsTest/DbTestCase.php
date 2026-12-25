<?php
namespace TeamsTest;

use Laminas\Authentication\Storage\NonPersistent;
use Laminas\Config\Reader\Ini;
use Laminas\Mvc\Application;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Laminas\Uri\Http;
use Omeka\Authentication\Storage\DoctrineWrapper;
use Omeka\Entity\User;
use Omeka\Mvc\Application as OmekaApplication;
use Omeka\Settings\AbstractSettings;
use Omeka\Test\DbTestCase as OmekaDbTestCase;
use Omeka\Test\TestCase;
use Teams\Service\CoreProjectionSync;

/**
 * Base class for tests that run against the real Omeka application and
 * database, with the Teams module installed and active.
 *
 * Mirrors Omeka\Test\DbTestCase: one application shared by all tests, and
 * each test runs inside a transaction that is rolled back afterwards. Unlike
 * that class, the application is booted with Omeka\Mvc\Application::init(),
 * which (unlike Laminas\Mvc\Application::init()) loads active modules.
 * Each test starts authenticated as the global admin.
 */
abstract class DbTestCase extends TestCase
{
    use Fixtures;

    private static ?Application $application = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->connection()->beginTransaction();
        $this->getServiceLocator()->get('Router')->setRequestUri(new Http('http://example.com'));
        $this->useInMemoryIdentityStorage();
        $this->loginAsAdmin();
    }

    public function tearDown(): void
    {
        $projection = $this->getServiceLocator()->get(CoreProjectionSync::class);
        $pending = $projection->hasPending();
        $projection->discardPending();
        $this->logout();
        $entityManager = $this->entityManager();
        $connection = $this->connection();
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        $this->resetSettingsCaches();
        $this->assertFalse(
            $pending,
            'Team links changed without the core projection being applied. Write through the API, or call Fixtures::applyProjection() after direct entity-manager writes.'
        );
        if ($entityManager->isOpen()) {
            $entityManager->clear();
        } else {
            // A failed flush closes the entity manager for good; start the
            // next test from a fresh application.
            self::resetApplication();
        }
        parent::tearDown();
    }

    protected function getServiceLocator(): ServiceLocatorInterface
    {
        return self::getApplication()->getServiceManager();
    }

    /**
     * Discards the in-memory caches of Omeka's settings services.
     *
     * Settings are cached on first read and the application is shared
     * between tests, so a value set in one test would outlive the rollback
     * of its transaction. An emptied cache is reloaded from the database on
     * next use.
     */
    private function resetSettingsCaches(): void
    {
        $cache = new \ReflectionProperty(AbstractSettings::class, 'cache');
        $cache->setAccessible(true);
        foreach (['Omeka\Settings', 'Omeka\Settings\User', 'Omeka\Settings\Site'] as $name) {
            $cache->setValue($this->getServiceLocator()->get($name), null);
        }
    }

    /**
     * Returns the shared application, booting it on first use.
     *
     * @return Application
     */
    public static function getApplication(): Application
    {
        if (!self::$application) {
            $config = require OMEKA_PATH . '/application/config/application.config.php';
            $config['connection'] = (new Ini())->fromFile(OMEKA_PATH . '/application/test/config/database.ini');
            self::$application = OmekaApplication::init($config);
        }
        return self::$application;
    }

    /**
     * Discards the shared application so the next test boots a new one.
     */
    public static function resetApplication(): void
    {
        self::$application = null;
    }

    /**
     * Drops every table in the test database.
     */
    public static function dropSchema(): void
    {
        OmekaDbTestCase::dropSchema();
    }

    /**
     * Installs a fresh Omeka S schema in the test database.
     */
    public static function installSchema(): void
    {
        OmekaDbTestCase::installSchema();
    }

    /**
     * Installs and activates Teams in the freshly installed test database.
     *
     * Called once from test/bootstrap.php. The application is then reset so
     * that tests boot one with Teams' configuration (entities, API adapters,
     * listeners) loaded.
     */
    public static function installModule(): void
    {
        $services = self::getApplication()->getServiceManager();
        $services->get('Router')->setRequestUri(new Http('http://example.com'));

        // The module manager authorizes installation against the identity.
        $userRepository = $services->get('Omeka\EntityManager')->getRepository(User::class);
        $storage = new DoctrineWrapper(new NonPersistent(), $userRepository);
        $storage->write($userRepository->findOneBy(['email' => 'admin@example.com']));
        $services->get('Omeka\AuthenticationService')->setStorage($storage);

        $moduleManager = $services->get('Omeka\ModuleManager');
        $moduleManager->install($moduleManager->getModule('Teams'));

        self::resetApplication();
    }
}
