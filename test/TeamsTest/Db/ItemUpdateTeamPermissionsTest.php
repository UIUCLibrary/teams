<?php

/**
 * Characterisation tests for Module::itemUpdate() and its wiring to
 * the `add_team` and `remove_team` keys.
 *
 * These tests pin CURRENT behaviour — they are not requirements. They
 * may fail if the implementation is refactored.
 *
 * @package TeamsTest\Db
 */

declare(strict_types=1);

namespace TeamsTest\Db;

use Doctrine\DBAL\ParameterType;
use TeamsTest\DbTestCase;

class ItemUpdateTeamPermissionsTest extends DbTestCase
{
    /**
     * The `add_team` key on itemUpdate sets the item's team assignment
     * when the item has no team yet.
     */
    public function testUpdateWithAddTeamAddsItemToTeam(): void
    {
        $team = $this->createTeam();
        $item = $this->createItem();

        $this->api()->update('items', $item->id(), ['add_team' => [$team->id()]], [], ['isPartial' => true]);
        $this->clearEntityManager();

        $count = $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team_resource WHERE team_id = ? AND resource_id = ?',
            [$team->id(), $item->id()],
            [ParameterType::INTEGER, ParameterType::INTEGER]
        );
        $this->assertSame(1, $count);
    }

    /**
     * The `add_team` key on itemUpdate with an item that already has
     * media (html) does NOT remove the media.
     */
    public function testUpdateWithAddTeamDoesNotRemoveExistingMedia(): void
    {
        $team = $this->createTeam();
        $item = $this->api()->create('items', [
            'o:media' => [['o:ingester' => 'html', 'html' => '<p>x</p>']],
        ])->getContent();
        $mediaId = $item->media()[0]->id();

        $this->api()->update('items', $item->id(), ['add_team' => [$team->id()]], [], ['isPartial' => true]);
        $this->clearEntityManager();

        $mediaAfter = $item->media();
        $this->assertCount(1, $mediaAfter);
        $this->assertSame($mediaId, $mediaAfter[0]->id());
    }

    /**
     * The `add_team` key on itemUpdate does NOT assign the item to
     * any sites (only the team itself).
     */
    public function testUpdateWithAddTeamDoesNotAssignToSites(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite();
        $item = $this->createItem();

        $this->api()->update('items', $item->id(), ['add_team' => [$team->id()]], [], ['isPartial' => true]);
        $this->clearEntityManager();

        $count = $this->itemSiteCount([$item->id()], $site->id());
        $this->assertSame(0, $count);
    }

    /**
     * The `remove_team` key on itemUpdate removes the team assignment.
     */
    public function testUpdateWithRemoveTeamRemovesItemFromTeam(): void
    {
        $team = $this->createTeam();
        $item = $this->createItem();

        // First add the item to the team.
        $this->addResourceToTeams($item->id(), [$team->id()]);

        // Then remove it via the API.
        $this->api()->update('items', $item->id(), ['remove_team' => [$team->id()]], [], ['isPartial' => true]);
        $this->clearEntityManager();

        $count = $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team_resource WHERE team_id = ? AND resource_id = ?',
            [$team->id(), $item->id()],
            [ParameterType::INTEGER, ParameterType::INTEGER]
        );
        $this->assertSame(0, $count);
    }

    /**
     * The `add_team` key on itemUpdate preserves the item's existing media
     * when the item already has media attached.
     */
    public function testUpdateWithAddTeamPreservesExistingMedia(): void
    {
        $team = $this->createTeam();
        $item = $this->api()->create('items', [
            'o:media' => [['o:ingester' => 'html', 'html' => '<p>x</p>']],
        ])->getContent();
        $mediaId = $item->media()[0]->id();

        $this->api()->update('items', $item->id(), ['add_team' => [$team->id()]], [], ['isPartial' => true]);
        $this->clearEntityManager();

        // Refresh the item to get the latest data.
        $item = $this->api()->read('items', $item->id())->getContent();
        $mediaAfter = $item->media();
        $this->assertCount(1, $mediaAfter);
        $this->assertSame($mediaId, $mediaAfter[0]->id());
    }
}
