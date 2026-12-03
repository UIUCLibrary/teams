<?php
namespace TeamsTest\Db;

use TeamsTest\DbTestCase;

/**
 * Item set updates that do not touch teams.
 */
class ItemSetUpdateTest extends DbTestCase
{
    /**
     * The add_team/remove_team keys are only present when the item set form
     * submits team changes, so Module::itemSetUpdate() must accept an update
     * without them (PHPUnit turns any warning it raises into a failure).
     */
    public function testUpdateWithoutTeamKeysSucceeds(): void
    {
        $team = $this->createTeam();
        $itemSet = $this->api()->create('item_sets', [
            'o:is_public' => false,
            'add_team' => [$team->id()],
        ])->getContent();

        $updated = $this->api()->update('item_sets', $itemSet->id(), ['o:is_public' => true], [], ['isPartial' => true])
            ->getContent();

        $this->assertTrue($updated->isPublic());
    }
}
