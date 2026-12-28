<?php
namespace TeamsTest\Db;

use TeamsTest\DbTestCase;

/**
 * Which teams items and their media join when they are created through the
 * API, as recorded by Module::itemCreate() and Module::itemBatchCreate().
 */
class ItemCreateTeamsTest extends DbTestCase
{
    /**
     * Returns the teams a resource belongs to, read back from the database,
     * with the number of team_resource rows for each team.
     *
     * @param int $resourceId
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

    public function testCreateWithTeamKeyAssignsItemToEachTeam(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();

        $item = $this->api()->create('items', [
            'o:title' => 'Team-keyed item',
            'team' => [$teamA->id(), $teamB->id()],
        ])->getContent();

        $this->assertSame(
            [$teamA->id() => 1, $teamB->id() => 1],
            $this->teamRowsFor($item->id())
        );
    }

    public function testCreateWithAddTeamKeyAssignsItemToTeam(): void
    {
        $teamA = $this->createTeam();

        $item = $this->api()->create('items', [
            'o:title' => 'Add-team item',
            'add_team' => [$teamA->id()],
        ])->getContent();

        $this->assertSame([$teamA->id() => 1], $this->teamRowsFor($item->id()));
    }

    public function testCreateWithoutTeamKeyAssignsCreatorsCurrentTeam(): void
    {
        $teamA = $this->createTeam();
        $this->addUserToTeam($this->currentUser(), $teamA, $this->createTeamRole(), true);

        $item = $this->api()->create('items', ['o:title' => 'Current-team item'])->getContent();

        $this->assertSame([$teamA->id() => 1], $this->teamRowsFor($item->id()));
    }

    public function testCreateWithoutTeamKeyAndNoCurrentTeamAssignsNoTeam(): void
    {
        $item = $this->api()->create('items', ['o:title' => 'Teamless item'])->getContent();

        $this->assertSame([], $this->teamRowsFor($item->id()));
    }

    /**
     * Known bug: media ingested as part of an item get their team rows from
     * itemCreate, not from the Media api.hydrate.post listener, because the
     * item has no id while its media hydrate. A fix that links media in both
     * places would add a second row per team and resource and fail here.
     */
    public function testKnownBugItemWithMediaGetsExactlyOneTeamRowPerResource(): void
    {
        $teamA = $this->createTeam();

        $item = $this->api()->create('items', [
            'o:title' => 'Item with html media',
            'team' => [$teamA->id()],
            'o:media' => [['o:ingester' => 'html', 'html' => '<p>fixture</p>']],
        ])->getContent();
        $media = $item->media();
        $this->assertCount(1, $media);

        $this->assertSame([$teamA->id() => 1], $this->teamRowsFor($item->id()));
        $this->assertSame([$teamA->id() => 1], $this->teamRowsFor($media[0]->id()));
    }

    /**
     * Known bug: batch create finalizes each item's subrequest, so
     * itemCreate links every new item to the owner's current team; the
     * batch request's own itemBatchCreate then persists the same rows a
     * second time and its flush dies on the duplicate primary key,
     * rolling the whole batch back.
     */
    public function testKnownBugBatchCreateWithOwnersCurrentTeamFailsOnDuplicateTeamRow(): void
    {
        $teamA = $this->createTeam();
        $this->addUserToTeam($this->currentUser(), $teamA, $this->createTeamRole(), true);

        try {
            $this->api()->batchCreate('items', [
                ['o:title' => 'Batch item one'],
                ['o:title' => 'Batch item two'],
            ]);
            $this->fail('Batch create was expected to fail when the owner has a current team.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('Duplicate entry', $e->getMessage());
        }
        $this->assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM team_resource'));
    }

    /**
     * Known bug: itemBatchCreate dereferences the owner's current team-user
     * row without checking that one exists, so batch-creating items as a user
     * who has no current team dies on calling getTeam() on null.
     */
    public function testKnownBugBatchCreateWithoutOwnersCurrentTeamFails(): void
    {
        try {
            $this->api()->batchCreate('items', [['o:title' => 'Batch item']]);
            $this->fail('Batch create was expected to fail when the owner has no current team.');
        } catch (\Error $e) {
            $this->assertStringContainsString('getTeam()', $e->getMessage());
        }
    }

    public function testCreateWithEmptyTeamKeyAssignsNoTeamEvenWithACurrentTeam(): void
    {
        $teamA = $this->createTeam();
        $this->addUserToTeam($this->currentUser(), $teamA, $this->createTeamRole(), true);

        $item = $this->api()->create('items', [
            'o:title' => 'Explicitly teamless item',
            'team' => [],
        ])->getContent();

        $this->assertSame([], $this->teamRowsFor($item->id()));
    }

    public function testCreateWithTeamKeyAndMediaAttachesItemAndMediaThroughTheService(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();

        $item = $this->api()->create('items', [
            'o:title' => 'Two-team item with media',
            'team' => [$teamA->id(), $teamB->id()],
            'o:media' => [['o:ingester' => 'html', 'html' => '<p>tm-1</p>']],
        ])->getContent();
        $media = $item->media();
        $this->assertCount(1, $media);

        $expected = [$teamA->id() => 1, $teamB->id() => 1];
        $this->assertSame($expected, $this->teamRowsFor($item->id()));
        $this->assertSame($expected, $this->teamRowsFor($media[0]->id()));
    }
}
