<?php
namespace TeamsTest\Db;

use TeamsTest\DbTestCase;

/**
 * The team an item created without a team key joins, via the
 * TeamContext::currentTeamId() fallback in Module::itemCreate().
 *
 * The fallback reads, never writes: the current membership wins, otherwise
 * the team joined first, and no membership is marked current. The test uses
 * the global admin because the Teams ACL assertion denies item create to
 * every other role without a current membership, so the no-current
 * membership fallback is only reachable by the admin. The unchanged paths
 * and the no-membership branch are pinned by ItemCreateTeamsTest.
 */
class ItemCreateFallbackTest extends DbTestCase
{
    public function testCreateWithoutTeamKeyAssignsFirstJoinedTeamWhenNoMembershipIsCurrent(): void
    {
        $admin = $this->currentUser();
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $this->addUserToTeam($admin, $teamA, $this->createTeamRole());
        $this->addUserToTeam($admin, $teamB, $this->createTeamRole());

        $item = $this->api()->create('items', ['o:title' => 'First-joined-team item'])->getContent();

        $this->assertSame([$teamA->id() => 1], $this->teamResourceRows($item->id()));

        // Resolving the fallback team never marks a membership current.
        $currentRows = $this->connection()->fetchAllAssociative(
            'SELECT COUNT(*) AS current_count FROM team_user WHERE user_id = ? AND is_current = 1',
            [$admin->getId()]
        );
        $this->assertSame(0, (int) $currentRows[0]['current_count']);
    }
}
