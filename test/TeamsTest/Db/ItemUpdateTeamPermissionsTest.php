<?php
namespace TeamsTest\Db;

use TeamsTest\DbTestCase;

/**
 * Which team changes Module::itemUpdate() applies when an item update carries
 * add_team / remove_team keys, pinned for non-admin members whose team
 * roles lack the relevant permission.
 */
class ItemUpdateTeamPermissionsTest extends DbTestCase
{
    /**
     * Returns the ids of the teams the resource belongs to, read back from
     * the database.
     */
    private function teamIdsFor(int $resourceId): array
    {
        $this->clearEntityManager();
        return array_map('intval', $this->connection()->fetchFirstColumn(
            'SELECT team_id FROM team_resource WHERE resource_id = ? ORDER BY team_id',
            [$resourceId]
        ));
    }

    /**
     * Returns the number of team_resource rows per team for a resource.
     *
     * @return array<int, int> Team id mapped to row count.
     */
    private function teamRowsFor(int $resourceId): array
    {
        $this->clearEntityManager();
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT team_id, COUNT(*) AS rows_linked FROM team_resource WHERE resource_id = ? GROUP BY team_id ORDER BY team_id',
            [$resourceId]
        );
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['team_id']] = (int) $row['rows_linked'];
        }
        return $counts;
    }

    public function testUpdateWithAddTeamByMemberLackingCanAddItemsKeepsItemOutOfTeam(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        // Current team: the role must let the member update the item.
        $roleA = $this->createTeamRole(['can_modify_resources' => 1]);
        // Added team: the role lacks can_add_items.
        $roleB = $this->createTeamRole(['can_add_items' => 0]);
        $user = $this->createUser();
        $this->addUserToTeam($user, $teamA, $roleA, true);
        $this->addUserToTeam($user, $teamB, $roleB);
        $item = $this->createItem([$teamA->id()]);

        $this->login($user);
        $this->clearEntityManager();

        $this->api()->update('items', $item->id(), ['add_team' => $teamB->id()], [], ['isPartial' => true]);

        $this->assertSame([$teamA->id()], $this->teamIdsFor($item->id()));
    }

    public function testUpdateWithRemoveTeamByMemberLackingCanDeleteResourcesKeepsTeamLink(): void
    {
        $teamA = $this->createTeam();
        // Role grants modification but not deletion, so the update itself
        // is allowed while removal of the team is not.
        $roleA = $this->createTeamRole(['can_modify_resources' => 1, 'can_delete_resources' => 0]);
        $user = $this->createUser();
        $this->addUserToTeam($user, $teamA, $roleA, true);
        $item = $this->createItem([$teamA->id()]);

        $this->login($user);
        $this->clearEntityManager();

        $this->api()->update('items', $item->id(), ['remove_team' => $teamA->id()], [], ['isPartial' => true]);

        $this->assertSame([$teamA->id()], $this->teamIdsFor($item->id()));
    }

    public function testUpdateWithAddTeamAlsoAssignsItemMediaToTeam(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();

        $item = $this->api()->create('items', [
            'o:title' => 'Item with media',
            'team' => [$teamA->id()],
            'o:media' => [['o:ingester' => 'html', 'html' => '<p>fixture</p>']],
        ])->getContent();
        $this->assertCount(1, $media = $item->media());
        $mediaId = $media[0]->id();

        $this->api()->update('items', $item->id(), ['add_team' => $teamB->id()], [], ['isPartial' => true]);

        $this->assertSame([$teamA->id() => 1, $teamB->id() => 1], $this->teamRowsFor($item->id()));
        $this->assertSame([$teamA->id() => 1, $teamB->id() => 1], $this->teamRowsFor($mediaId));
    }

    public function testUpdateWithAddTeamPutsItemOnAddedTeamsSites(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $site = $this->createSite([$teamB->id()]);
        $item = $this->createItem([$teamA->id()]);

        $this->api()->update('items', $item->id(), ['add_team' => $teamB->id()], [], ['isPartial' => true]);

        $this->clearEntityManager();
        $this->assertSame(1, $this->itemSiteCount([$item->id()], $site->id()));
    }
}
