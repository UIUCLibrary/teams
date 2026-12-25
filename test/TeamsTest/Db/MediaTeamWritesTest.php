<?php
namespace TeamsTest\Db;

use TeamsTest\DbTestCase;

/**
 * Team associations written when a media is created or updated through the
 * media API by itself, rather than as part of an item payload.
 *
 * Module::addMedia(), on Media api.hydrate.post for creates, copies every
 * team the media's item belongs to onto the media. Module::itemSetUpdate(),
 * also attached to Media api.hydrate.post, handles the add_team and
 * remove_team keys on updates, keyed by the media's own resource id.
 */
class MediaTeamWritesTest extends DbTestCase
{
    private const HTML = '<p>fixture</p>';

    public function testCreateAddsMediaToEveryTeamOfItsItem(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $item = $this->createItem([$teamA->id(), $teamB->id()]);

        $mediaId = $this->addHtmlMedia($item->id());

        $this->assertSame([$teamA->id() => 1, $teamB->id() => 1], $this->teamRowsFor($mediaId));
        $this->assertSame([$teamA->id() => 1, $teamB->id() => 1], $this->teamRowsFor($item->id()));
    }

    public function testCreateForItemWithoutTeamsAssignsMediaNoTeam(): void
    {
        $item = $this->createItem();

        $mediaId = $this->addHtmlMedia($item->id());

        $this->assertSame([], $this->teamRowsFor($mediaId));
    }

    public function testUpdateWithAddTeamAssignsMediaToTeam(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $item = $this->createItem([$teamA->id()]);
        $mediaId = $this->addHtmlMedia($item->id());

        $this->updateMediaWithTeams($mediaId, addTeam: [$teamB->id()]);

        $this->assertSame([$teamA->id() => 1, $teamB->id() => 1], $this->teamRowsFor($mediaId));
        // The update is keyed by the media's id, so the item keeps only its own teams.
        $this->assertSame([$teamA->id() => 1], $this->teamRowsFor($item->id()));
    }

    public function testUpdateWithRemoveTeamUnassignsMediaFromTeam(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $item = $this->createItem([$teamA->id(), $teamB->id()]);
        $mediaId = $this->addHtmlMedia($item->id());

        $this->updateMediaWithTeams($mediaId, removeTeam: [$teamA->id()]);

        $this->assertSame([$teamB->id() => 1], $this->teamRowsFor($mediaId));
        // Removing the media's team does not touch the item's rows.
        $this->assertSame([$teamA->id() => 1, $teamB->id() => 1], $this->teamRowsFor($item->id()));
    }

    /**
     * Adds an html media to an existing item through the media API.
     *
     * @param int $itemId
     * @return int The new media's id.
     */
    private function addHtmlMedia(int $itemId): int
    {
        $media = $this->api()->create('media', [
            'o:item' => ['o:id' => $itemId],
            'o:ingester' => 'html',
            'html' => self::HTML,
        ])->getContent();
        return $media->id();
    }

    /**
     * Submits a media update carrying the form-only team keys.
     *
     * The html value is resubmitted unchanged so the media source stays the
     * same; only the team keys are of interest.
     *
     * @param int $mediaId
     * @param int[] $addTeam
     * @param int[] $removeTeam
     */
    private function updateMediaWithTeams(int $mediaId, array $addTeam = [], array $removeTeam = []): void
    {
        $content = ['html' => self::HTML];
        if ($addTeam) {
            $content['add_team'] = $addTeam;
        }
        if ($removeTeam) {
            $content['remove_team'] = $removeTeam;
        }
        $this->api()->update('media', $mediaId, $content, [], ['isPartial' => true]);
    }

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
}
