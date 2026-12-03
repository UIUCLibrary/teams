<?php
namespace TeamsTest;

use Laminas\ServiceManager\ServiceLocatorInterface;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * Base class for tests that dispatch HTTP requests through the full MVC
 * stack, with the Teams module installed and active.
 *
 * Each test gets a fresh application whose database work runs inside a
 * transaction that is rolled back afterwards. Each test starts
 * authenticated as the global admin.
 */
abstract class HttpControllerTestCase extends AbstractHttpControllerTestCase
{
    use Fixtures;

    public function setUp(): void
    {
        parent::setUp();
        $this->connection()->beginTransaction();
        $this->useInMemoryIdentityStorage();
        $this->loginAsAdmin();
    }

    public function tearDown(): void
    {
        $connection = $this->connection();
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        parent::tearDown();
    }

    /**
     * Dispatches a request, also exposing its URI as $_SERVER['REQUEST_URI'],
     * which some Teams templates read directly.
     */
    public function dispatch($url, $method = null, $params = [], $isXmlHttpRequest = false)
    {
        $_SERVER['REQUEST_URI'] = $url;
        parent::dispatch($url, $method, $params, $isXmlHttpRequest);
    }

    protected function getServiceLocator(): ServiceLocatorInterface
    {
        return $this->getApplicationServiceLocator();
    }
}
