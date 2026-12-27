<?php
namespace TeamsTest\Db;

use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Entity\User;
use Teams\Api\Representation\TeamRepresentation;
use Teams\Api\Representation\TeamRoleRepresentation;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Team memberships saved by the Teams section of the user edit form.
 *
 * Module::userUpdate() diffs the submitted teams against the user's
 * team_user rows: it adds and removes only the memberships that changed,
 * updates a kept membership's role in place, and re-syncs the user's site
 * permissions accordingly.
 *
 * Each test starts with a site_admin user who is the current manager of
 * team X, which grants site X, plus an unrelated team Y.
 */
class UserTeamsUpdateTest extends DbTestCase
{
    private TeamRoleRepresentation $managerRole;

    private TeamRoleRepresentation $viewerRole;

    private TeamRepresentation $teamX;

    private TeamRepresentation $teamY;

    private SiteRepresentation $siteX;

    private User $user;

    public function setUp(): void
    {
        parent::setUp();
        $this->managerRole = $this->createTeamRole(TeamRolePermissions::ALL);
        $this->viewerRole = $this->createTeamRole(TeamRolePermissions::NONE);
        $this->teamX = $this->createTeam();
        $this->teamY = $this->createTeam();
        $this->siteX = $this->createSite([$this->teamX->id()]);
        $this->clearEntityManager();
        $this->user = $this->createUser('site_admin');
        $this->addUserToTeam($this->user, $this->teamX, $this->managerRole, true);
        $this->clearEntityManager();
    }

    public function testManagerMembershipGrantsAdminOnTeamSite(): void
    {
        $this->assertSame($this->managerRole->id(), (int) $this->membership($this->teamX)['role_id']);
        $this->assertSame('admin', $this->siteRole());
    }

    public function testAddingTeamKeepsExistingMembershipRow(): void
    {
        $membershipId = $this->membership($this->teamX)['id'];

        $this->submitUserTeams([$this->teamX->id() => $this->managerRole, $this->teamY->id() => $this->viewerRole]);

        $this->assertSame($membershipId, $this->membership($this->teamX)['id']);
    }

    public function testAddingTeamKeepsCurrentTeam(): void
    {
        $this->submitUserTeams([$this->teamX->id() => $this->managerRole, $this->teamY->id() => $this->viewerRole]);

        // The added membership is unranked, so team X remains the current
        // team: greatest current_rank, ties broken by the one joined first.
        $this->assertSame($this->teamX->id(), $this->currentTeamId($this->user->getId()));
    }

    public function testAddingTeamCreatesMembership(): void
    {
        $this->submitUserTeams([$this->teamX->id() => $this->managerRole, $this->teamY->id() => $this->viewerRole]);

        $this->assertSame(1, $this->countMemberships($this->teamY));
    }

    public function testChangingRoleUpdatesMembershipRowInPlace(): void
    {
        $membershipId = $this->membership($this->teamX)['id'];
        $this->submitUserTeams([$this->teamX->id() => $this->managerRole, $this->teamY->id() => $this->viewerRole]);

        $this->submitUserTeams([$this->teamX->id() => $this->viewerRole, $this->teamY->id() => $this->viewerRole]);

        $membership = $this->membership($this->teamX);
        $this->assertSame($membershipId, $membership['id']);
        $this->assertSame($this->viewerRole->id(), (int) $membership['role_id']);
    }

    public function testChangingRoleResyncsSitePermission(): void
    {
        $this->submitUserTeams([$this->teamX->id() => $this->managerRole, $this->teamY->id() => $this->viewerRole]);

        $this->submitUserTeams([$this->teamX->id() => $this->viewerRole, $this->teamY->id() => $this->viewerRole]);

        $this->assertSame('viewer', $this->siteRole());
    }

    public function testRemovingTeamDeletesMembershipAndItsSitePermission(): void
    {
        $this->submitUserTeams([$this->teamX->id() => $this->viewerRole, $this->teamY->id() => $this->viewerRole]);

        $this->submitUserTeams([$this->teamY->id() => $this->viewerRole]);

        $this->assertSame(0, $this->countMemberships($this->teamX));
        $this->assertNull($this->siteRole());
    }

    public function testRemovingTeamKeepsOtherMembership(): void
    {
        $this->submitUserTeams([$this->teamX->id() => $this->viewerRole, $this->teamY->id() => $this->viewerRole]);

        $this->submitUserTeams([$this->teamY->id() => $this->viewerRole]);

        $this->assertSame(1, $this->countMemberships($this->teamY));
    }

    /**
     * Submits the user form's Teams section as the global admin.
     *
     * @param array<int, TeamRoleRepresentation> $rolesByTeam Team role by team id.
     */
    private function submitUserTeams(array $rolesByTeam): void
    {
        $this->api()->update('users', $this->user->getId(), [
            'o-module-teams:Team' => array_keys($rolesByTeam),
            'o-module-teams:TeamRole' => array_map(fn (TeamRoleRepresentation $role) => $role->id(), $rolesByTeam),
        ], [], ['isPartial' => true]);
        $this->clearEntityManager();
    }

    /**
     * @param TeamRepresentation $team
     * @return array<string, mixed>
     */
    private function membership(TeamRepresentation $team): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT id, role_id, current_rank FROM team_user WHERE team_id = ? AND user_id = ?',
            [$team->id(), $this->user->getId()]
        );
        $this->assertIsArray($row, 'The user is a member of the team.');
        return $row;
    }

    /**
     * The user's current team id: the membership with the greatest
     * current_rank, ties broken by the one joined first.
     */
    private function currentTeamId(int $userId): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT team_id FROM team_user WHERE user_id = ? ORDER BY current_rank DESC, id ASC LIMIT 1',
            [$userId]
        );
    }

    private function countMemberships(TeamRepresentation $team): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team_user WHERE team_id = ? AND user_id = ?',
            [$team->id(), $this->user->getId()]
        );
    }

    private function siteRole(): ?string
    {
        return $this->sitePermissionRoles([$this->user->getId()], $this->siteX->id())[$this->user->getId()] ?? null;
    }
}
