<?php
namespace TeamsTest\Db;

use Omeka\Api\Representation\ItemSetRepresentation;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Which teams an item set joins when it is created or updated through the
 * API, as recorded by Module::itemSetCreate() and Module::itemSetUpdate().
 */
class ItemSetTeamWritesTest extends DbTestCase
{
    /**
     * Creates an item set assigned to teams, as the admin form submits it.
     *
     * @param int[] $teamIds
     * @return ItemSetRepresentation
     */
    private function createItemSet(array $teamIds): ItemSetRepresentation
    {
        return $this->api()->create('item_sets', [
            'o:title' => $this->uniqueName('item set'),
            'o:is_public' => false,
            'add_team' => $teamIds,
        ])->getContent();
    }

    public function testCreateWithAddTeamAssignsItemSetToTeam(): void
    {
        $teamA = $this->createTeam();

        $itemSet = $this->createItemSet([$teamA->id()]);

        $this->assertSame([$teamA->id() => 1], $this->teamResourceRows($itemSet->id()));
    }

    public function testCreateWithoutTeamKeyAndNoCurrentTeamAssignsNoTeam(): void
    {
        $itemSet = $this->api()->create('item_sets', [
            'o:title' => $this->uniqueName('item set'),
            'o:is_public' => false,
        ])->getContent();

        $this->assertSame(1, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM item_set WHERE id = ?',
            [$itemSet->id()]
        ));
        $this->assertSame([], $this->teamResourceRows($itemSet->id()));
    }

    public function testCreateWithoutTeamKeyAssignsCreatorsCurrentTeam(): void
    {
        $team = $this->createTeam();
        $this->addUserToTeam($this->currentUser(), $team, $this->createTeamRole(TeamRolePermissions::ALL), true);

        $itemSet = $this->api()->create('item_sets', [
            'o:title' => $this->uniqueName('item set'),
            'o:is_public' => false,
        ])->getContent();

        $this->assertSame([$team->id() => 1], $this->teamResourceRows($itemSet->id()));
    }

    public function testCreateWithTeamKeyAssignsItemSetToEachTeam(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();

        $itemSet = $this->api()->create('item_sets', [
            'o:title' => $this->uniqueName('item set'),
            'o:is_public' => false,
            'team' => [$teamA->id(), $teamB->id()],
        ])->getContent();

        $this->assertSame(
            [$teamA->id() => 1, $teamB->id() => 1],
            $this->teamResourceRows($itemSet->id())
        );
    }

    public function testCreateWithScalarAddTeamAssignsThatTeam(): void
    {
        $teamA = $this->createTeam();

        $itemSet = $this->api()->create('item_sets', [
            'o:title' => $this->uniqueName('item set'),
            'o:is_public' => false,
            'add_team' => $teamA->id(),
        ])->getContent();

        $this->assertSame([$teamA->id() => 1], $this->teamResourceRows($itemSet->id()));
    }

    public function testUpdateWithAddTeamAddsTeamKeepingExistingTeams(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $itemSet = $this->createItemSet([$teamA->id()]);

        $this->api()->update(
            'item_sets',
            $itemSet->id(),
            ['add_team' => [$teamB->id()]],
            [],
            ['isPartial' => true]
        );

        $this->assertSame(
            [$teamA->id() => 1, $teamB->id() => 1],
            $this->teamResourceRows($itemSet->id())
        );
    }

    public function testUpdateWithRemoveTeamUnlinksOnlyThatTeam(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $itemSet = $this->createItemSet([$teamA->id(), $teamB->id()]);

        $this->api()->update(
            'item_sets',
            $itemSet->id(),
            ['remove_team' => [$teamA->id()]],
            [],
            ['isPartial' => true]
        );

        $this->assertSame([$teamB->id() => 1], $this->teamResourceRows($itemSet->id()));
    }

    /**
     * Unlike itemUpdate, itemSetUpdate iterates add_team directly, so a
     * scalar (what the item edit form sends for a single team) dies on a
     * foreach warning and the transactional API manager rolls the whole
     * update back, teams and all.
     */
    public function testUpdateWithScalarAddTeamWarnsAndChangesNoTeams(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $itemSet = $this->createItemSet([$teamA->id()]);

        try {
            $this->api()->update(
                'item_sets',
                $itemSet->id(),
                ['add_team' => $teamB->id()],
                [],
                ['isPartial' => true]
            );
            $this->fail('A scalar add_team was expected to warn.');
        } catch (\PHPUnit\Framework\Error\Warning $e) {
            $this->assertStringContainsString('foreach', $e->getMessage());
        }

        $this->assertSame([$teamA->id() => 1], $this->teamResourceRows($itemSet->id()));
    }

    /**
     * The scalar remove_team dies on the same foreach warning before any
     * team is unlinked, so the update rolls back with its links intact.
     */
    public function testUpdateWithScalarRemoveTeamWarnsAndKeepsTeamLinks(): void
    {
        $teamA = $this->createTeam();
        $itemSet = $this->createItemSet([$teamA->id()]);

        try {
            $this->api()->update(
                'item_sets',
                $itemSet->id(),
                ['remove_team' => $teamA->id()],
                [],
                ['isPartial' => true]
            );
            $this->fail('A scalar remove_team was expected to warn.');
        } catch (\PHPUnit\Framework\Error\Warning $e) {
            $this->assertStringContainsString('foreach', $e->getMessage());
        }

        $this->assertSame([$teamA->id() => 1], $this->teamResourceRows($itemSet->id()));
    }

    public function testAddTeamByMemberWithoutAddPermissionInTeamAddsNoTeam(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        // Current team: the role must let the member update the item set.
        $roleA = $this->createTeamRole(['can_modify_resources' => 1]);
        // Added team: the role lacks can_add_items.
        $roleB = $this->createTeamRole(['can_add_items' => 0]);
        $user = $this->createUser();
        $this->addUserToTeam($user, $teamA, $roleA, true);
        $this->addUserToTeam($user, $teamB, $roleB);
        $itemSet = $this->createItemSet([$teamA->id()]);

        $this->login($user);
        $this->clearEntityManager();

        $this->api()->update(
            'item_sets',
            $itemSet->id(),
            ['add_team' => [$teamB->id()]],
            [],
            ['isPartial' => true]
        );

        $this->assertSame([$teamA->id() => 1], $this->teamResourceRows($itemSet->id()));
    }

    public function testRemoveTeamByMemberWithoutDeletePermissionKeepsTeamLink(): void
    {
        $teamA = $this->createTeam();
        // The role grants modification but not deletion, so the update is
        // allowed while removal of the team is not.
        $roleA = $this->createTeamRole(['can_modify_resources' => 1, 'can_delete_resources' => 0]);
        $user = $this->createUser();
        $this->addUserToTeam($user, $teamA, $roleA, true);
        $itemSet = $this->createItemSet([$teamA->id()]);

        $this->login($user);
        $this->clearEntityManager();

        $this->api()->update(
            'item_sets',
            $itemSet->id(),
            ['remove_team' => [$teamA->id()]],
            [],
            ['isPartial' => true]
        );

        $this->assertSame([$teamA->id() => 1], $this->teamResourceRows($itemSet->id()));
    }
}
