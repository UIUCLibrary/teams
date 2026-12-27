<?php
namespace TeamsTest\Db;

use Omeka\Api\Exception\PermissionDeniedException;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * The current-team rule the ACL assertion applies to users whose
 * memberships include no is_current row: the team joined first decides.
 *
 * A member of one team without a current membership can create and update
 * that team's items through the API; a user with no memberships is denied;
 * and when the first-joined team's role lacks the permission, a later
 * team's role does not help — the first-joined membership decides when
 * none is current.
 */
class AclFallbackCurrentTeamTest extends DbTestCase
{
    public function testMemberWithoutCurrentMembershipCanCreateAndUpdateInFirstJoinedTeam(): void
    {
        $user = $this->createUser('editor');
        $team = $this->createTeam();
        $otherTeam = $this->createTeam();
        $this->addUserToTeam($user, $team, $this->createTeamRole(TeamRolePermissions::ALL));

        // No membership is marked current: the first-joined team decides.
        $this->login($user);
        $this->clearEntityManager();

        $item = $this->api()->create('items', ['o:title' => 'Fallback-team item'])->getContent();
        $this->assertSame([$team->id() => 1], $this->teamResourceRows($item->id()));

        $this->clearEntityManager();
        $this->api()->update('items', $item->id(), ['o:title' => 'Updated by fallback team']);

        // An item of another team is not in the member's team: denied.
        $this->loginAsAdmin();
        $otherItem = $this->api()->create('items', [
            'o:title' => 'Other-team item',
            'o:is_public' => false,
            'add_team' => [$otherTeam->id()],
        ])->getContent();

        $this->login($user);
        $this->clearEntityManager();

        $this->expectException(PermissionDeniedException::class);
        $this->api()->update('items', $otherItem->id(), ['o:title' => 'Nope']);
    }

    public function testUserWithNoMembershipsCannotCreateItem(): void
    {
        $this->login($this->createUser('editor'));
        $this->clearEntityManager();

        $this->expectException(PermissionDeniedException::class);
        $this->api()->create('items', ['o:title' => 'Denied item']);
    }

    public function testFirstJoinedTeamRoleDecidesWhenNoneIsCurrent(): void
    {
        $user = $this->createUser('editor');
        $firstTeam = $this->createTeam();
        $secondTeam = $this->createTeam();
        $this->addUserToTeam($user, $firstTeam, $this->createTeamRole());
        $this->addUserToTeam($user, $secondTeam, $this->createTeamRole(TeamRolePermissions::ALL));

        $this->login($user);
        $this->clearEntityManager();

        $this->expectException(PermissionDeniedException::class);
        $this->api()->create('items', ['o:title' => 'Denied by first-joined role']);
    }
}
