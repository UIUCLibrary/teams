<?php
namespace TeamsTest\Db;

use Doctrine\DBAL\Connection;
use Omeka\Api\Manager;
use Omeka\Api\Request;
use TeamsTest\DbTestCase;

/**
 * Spike for ADR-016: can an API operation and the core-projection
 * recompute that follows it share one database transaction?
 *
 * The prototype wraps the outermost Manager::execute() in a transaction
 * (nested calls join it) and runs a "recompute" callback before committing.
 * These tests pin what that buys and what it requires.
 */
class ApiTransactionSpikeTest extends DbTestCase
{
    /**
     * Builds a prototype transactional API manager.
     *
     * @param callable $beforeCommit Runs after the outermost operation,
     *     inside the transaction, like a projection recompute would.
     * @return Manager
     */
    private function transactionalManager(callable $beforeCommit): Manager
    {
        $services = $this->getServiceLocator();
        $connection = $this->connection();
        $entityManager = $this->entityManager();
        return new class($services->get('Omeka\ApiAdapterManager'), $services->get('Omeka\Acl'), $services->get('Omeka\Logger'), $services->get('MvcTranslator'), $connection, $entityManager, $beforeCommit) extends Manager {
            private Connection $connection;
            private $entityManager;
            private $beforeCommit;
            private int $depth = 0;

            public function __construct($adapters, $acl, $logger, $translator, Connection $connection, $entityManager, callable $beforeCommit)
            {
                parent::__construct($adapters, $acl, $logger, $translator);
                $this->connection = $connection;
                $this->entityManager = $entityManager;
                $this->beforeCommit = $beforeCommit;
            }

            public function execute(Request $request)
            {
                if ($this->depth++ > 0) {
                    try {
                        return parent::execute($request);
                    } finally {
                        $this->depth--;
                    }
                }
                $this->connection->beginTransaction();
                try {
                    $response = parent::execute($request);
                    ($this->beforeCommit)();
                    $this->entityManager->flush();
                    $this->connection->commit();
                    return $response;
                } catch (\Throwable $e) {
                    $this->connection->rollBack();
                    throw $e;
                } finally {
                    $this->depth--;
                }
            }
        };
    }

    /**
     * Restarts this test's rolled-back transaction with the given nesting
     * behaviour, which DBAL only allows changing outside a transaction.
     * In production the module would set it once while bootstrapping.
     */
    private function restartTestTransaction(bool $savepoints): void
    {
        $connection = $this->connection();
        $connection->rollBack();
        $connection->setNestTransactionsWithSavepoints($savepoints);
        $connection->beginTransaction();
    }

    public function tearDown(): void
    {
        parent::tearDown();
        $this->connection()->setNestTransactionsWithSavepoints(false);
    }

    private function teamCount(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM team');
    }

    public function testWithoutWrapperAFailingRecomputeLeavesTheOperationCommitted(): void
    {
        $listener = function () {
            throw new \RuntimeException('recompute failed');
        };
        $shared = $this->getServiceLocator()->get('SharedEventManager');
        $shared->attach('Teams\Api\Adapter\TeamAdapter', 'api.create.post', $listener);
        try {
            $this->createTeam();
            $this->fail('Expected the listener to throw.');
        } catch (\RuntimeException $e) {
            $this->assertSame('recompute failed', $e->getMessage());
        } finally {
            $shared->detach($listener, 'Teams\Api\Adapter\TeamAdapter', 'api.create.post');
        }

        $this->assertSame(1, $this->teamCount());
    }

    public function testWrapperRollsBackTheOperationWhenTheRecomputeFails(): void
    {
        $this->restartTestTransaction(true);
        $api = $this->transactionalManager(function () {
            throw new \RuntimeException('recompute failed');
        });

        try {
            $api->create('team', ['o:name' => $this->uniqueName('team'), 'o:description' => 'x']);
            $this->fail('Expected the recompute to throw.');
        } catch (\RuntimeException $e) {
            $this->assertSame('recompute failed', $e->getMessage());
        }

        $this->assertSame(0, $this->teamCount());
    }

    public function testWithSavepointsWritesStillWorkAfterARolledBackOperation(): void
    {
        $this->restartTestTransaction(true);
        $state = new \ArrayObject(['fail' => true]);
        $api = $this->transactionalManager(function () use ($state) {
            if ($state['fail']) {
                throw new \RuntimeException('recompute failed');
            }
        });
        try {
            $api->create('team', ['o:name' => $this->uniqueName('team'), 'o:description' => 'x']);
        } catch (\RuntimeException $e) {
        }
        $this->entityManager()->clear();
        $this->loginAsAdmin();

        $state['fail'] = false;
        $api->create('team', ['o:name' => $this->uniqueName('team'), 'o:description' => 'y']);

        $this->assertSame(1, $this->teamCount());
    }

    public function testWithoutSavepointsARolledBackNestedOperationPoisonsTheOuterTransaction(): void
    {
        $this->restartTestTransaction(false);
        $api = $this->transactionalManager(function () {
            throw new \RuntimeException('recompute failed');
        });
        try {
            $api->create('team', ['o:name' => $this->uniqueName('team'), 'o:description' => 'x']);
        } catch (\RuntimeException $e) {
        }

        $this->assertTrue($this->connection()->isRollbackOnly());
    }

    public function testNestedApiCallsJoinTheOuterTransaction(): void
    {
        $this->restartTestTransaction(true);
        $levels = [];
        $api = $this->transactionalManager(function () use (&$levels) {
            $levels[] = $this->connection()->getTransactionNestingLevel();
        });

        // A team update with sites creates team-site rows through nested work.
        $team = $api->create('team', ['o:name' => $this->uniqueName('team'), 'o:description' => 'x'])->getContent();
        $site = $this->createSite();
        $api->update('team', $team->id(), [
            'o:name' => $team->name(),
            'o:description' => 'x',
            'o:team_users' => [],
            'o:team_sites' => [$site->id()],
        ]);

        // The test's own transaction is level 1; the wrapper's is level 2.
        $this->assertSame([2, 2], $levels);
    }
}
