<?php
namespace TeamsTest\Db;

use TeamsTest\DbTestCase;

/**
 * Team ids submitted as a scalar or a list to Module::itemUpdate().
 */
class ItemTeamUpdateTest extends DbTestCase
{
    /**
     * Returns the ids of the teams the resource belongs to.
     */
    private function teamIdsFor(int $resourceId): array
    {
        $this->clearEntityManager();
        return array_map('intval', $this->connection()->fetchFirstColumn(
            'SELECT team_id FROM team_resource WHERE resource_id = ? ORDER BY team_id',
            [$resourceId]
        ));
    }

    public function testUpdateWithScalarAddTeamAddsItemToTeam(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $item = $this->createItem([$teamA->id()]);

        $this->api()->update('items', $item->id(), ['add_team' => $teamB->id()], [], ['isPartial' => true]);

        $this->assertSame([$teamA->id(), $teamB->id()], $this->teamIdsFor($item->id()));
    }

    public function testUpdateWithArrayAddTeamAddsItemToEachTeam(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $item = $this->createItem([]);

        $this->api()->update('items', $item->id(), ['add_team' => [$teamA->id(), $teamB->id()]], [], ['isPartial' => true]);

        $this->assertSame([$teamA->id(), $teamB->id()], $this->teamIdsFor($item->id()));
    }

    public function testUpdateWithScalarRemoveTeamRemovesItemFromTeam(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $item = $this->createItem([$teamA->id(), $teamB->id()]);

        $this->api()->update('items', $item->id(), ['remove_team' => $teamA->id()], [], ['isPartial' => true]);

        $this->assertSame([$teamB->id()], $this->teamIdsFor($item->id()));
    }
}
