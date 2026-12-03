<?php
namespace TeamsTest\Db;

use Teams\Api\Manager;
use Teams\Service\CoreProjectionSync;
use TeamsTest\DbTestCase;

/**
 * Teams\Api\Manager runs each outermost API write and the core-projection
 * update that follows it in one transaction (ADR-016).
 */
class ApiManagerTest extends DbTestCase
{
    private function itemCount(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM item');
    }

    public function testTeamsReplacesTheOmekaApiManager(): void
    {
        $this->assertInstanceOf(Manager::class, $this->getServiceLocator()->get('Omeka\ApiManager'));
    }

    public function testFailingWriteRollsBackItsNestedWrites(): void
    {
        $team = $this->createTeam();
        $teamCount = (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM team');
        $itemCount = $this->itemCount();
        $events = $this->getServiceLocator()->get('SharedEventManager');
        $listener = function () {
            $this->api()->create('team', ['o:name' => 'Nested', 'o:description' => '']);
            throw new \RuntimeException('Listener failure');
        };
        $events->attach('Omeka\Api\Adapter\ItemAdapter', 'api.create.post', $listener);

        try {
            $this->api()->create('items', ['team' => [$team->id()]]);
            $this->fail('Expected the listener to abort the write.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Listener failure', $e->getMessage());
        } finally {
            $events->detach($listener, 'Omeka\Api\Adapter\ItemAdapter');
        }
        $this->clearEntityManager();

        $this->assertSame($itemCount, $this->itemCount());
        $this->assertSame($teamCount, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM team'));
        $this->assertSame(0, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team_resource WHERE team_id = ?',
            [$team->id()]
        ));
        $this->assertFalse($this->getServiceLocator()->get(CoreProjectionSync::class)->hasPending());
    }

    public function testFailingProjectionRollsBackTheWrite(): void
    {
        $team = $this->createTeam();
        $this->createSite([$team->id()]);
        $services = $this->getServiceLocator();
        $projection = $services->get(CoreProjectionSync::class);
        $failingProjection = $this->getMockBuilder(CoreProjectionSync::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['flushPending', 'snapshotPending', 'restorePending'])
            ->getMock();
        $failingProjection->method('flushPending')->willThrowException(new \RuntimeException('Projection failure'));
        $failingProjection->method('snapshotPending')->willReturn(['snapshot']);
        $failingProjection->expects($this->once())->method('restorePending')->with(['snapshot']);
        $manager = new Manager(
            $services->get('Omeka\ApiAdapterManager'),
            $services->get('Omeka\Acl'),
            $services->get('Omeka\Logger'),
            $services->get('MvcTranslator'),
            $failingProjection,
            $this->connection()
        );
        $itemCount = $this->itemCount();

        try {
            $manager->create('items', ['team' => [$team->id()]]);
            $this->fail('Expected the projection to abort the write.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Projection failure', $e->getMessage());
        }
        // The real projection recorded the item through entity events.
        $projection->discardPending();
        $this->clearEntityManager();

        $this->assertSame($itemCount, $this->itemCount());
    }

    public function testFailedWriteKeepsChangesRecordedBeforeIt(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite([$team->id()]);
        $itemId = $this->createItem()->id();
        $this->addResourceToTeamsWithoutProjection($itemId, $team->id());
        $projection = $this->getServiceLocator()->get(CoreProjectionSync::class);
        $this->assertTrue($projection->hasPending());

        try {
            $this->api()->create('sites', ['o:slug' => 'not a valid slug']);
            $this->fail('Expected the create to fail validation.');
        } catch (\Omeka\Api\Exception\ValidationException $e) {
        }

        $this->assertTrue($projection->hasPending(), 'The rollback must not drop changes committed before the write.');
        $projection->flushPending();
        $this->assertSame(1, $this->itemSiteCount([$itemId], $site->id()));
    }

    private function addResourceToTeamsWithoutProjection(int $itemId, int $teamId): void
    {
        $entityManager = $this->entityManager();
        $entityManager->persist(new \Teams\Entity\TeamResource(
            $entityManager->find(\Teams\Entity\Team::class, $teamId),
            $entityManager->find(\Omeka\Entity\Item::class, $itemId)
        ));
        $entityManager->flush();
    }
}
