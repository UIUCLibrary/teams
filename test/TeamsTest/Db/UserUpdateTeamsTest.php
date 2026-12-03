<?php
namespace TeamsTest\Db;

use Omeka\Entity\User;
use Teams\Api\Representation\TeamRepresentation;
use Teams\Api\Representation\TeamRoleRepresentation;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * The default-team handling of Module::userUpdate(), which runs on the users
 * API update. A submitted o-module-teams:DefaultTeam is honored only when
 * the request also carries the o-module-teams:Team key, and only when the
 * acting user is a global admin or the updated user themself; the membership
 * diff itself is global-admin-only (covered by UserTeamsUpdateTest).
 */
class UserUpdateTeamsTest extends DbTestCase
{
    public function testUpdateWithoutTeamKeyIgnoresDefaultTeam(): void
    {
        [$user, $teamA, $teamB] = $this->userInTwoTeams();

        $this->submitUserForm($user, [
            'o-module-teams:DefaultTeam' => $teamB->id(),
        ]);

        $this->assertSame(1, (int) $this->membershipRow($teamA->id(), $user->getId())['is_current']);
        $this->assertNull($this->membershipRow($teamB->id(), $user->getId())['is_current']);
    }

    /**
     * The team the user stops being current in is cleared to NULL, not 0, so
     * the unique user_id+is_current constraint stays satisfiable.
     */
    public function testGlobalAdminChangesDefaultTeam(): void
    {
        [$user, $teamA, $teamB, $role] = $this->userInTwoTeams();

        $this->submitUserForm($user, [
            'o-module-teams:Team' => [$teamA->id(), $teamB->id()],
            'o-module-teams:TeamRole' => [$teamA->id() => $role->id(), $teamB->id() => $role->id()],
            'o-module-teams:DefaultTeam' => $teamB->id(),
        ]);

        $this->assertSame(1, (int) $this->membershipRow($teamB->id(), $user->getId())['is_current']);
        $this->assertNull($this->membershipRow($teamA->id(), $user->getId())['is_current']);
    }

    public function testUserChangesOwnDefaultTeam(): void
    {
        [$user, $teamA, $teamB, $role] = $this->userInTwoTeams();
        $this->login($user);

        $this->submitUserForm($user, [
            'o-module-teams:Team' => [$teamA->id(), $teamB->id()],
            'o-module-teams:TeamRole' => [$teamA->id() => $role->id(), $teamB->id() => $role->id()],
            'o-module-teams:DefaultTeam' => $teamB->id(),
        ]);

        $this->assertSame(1, (int) $this->membershipRow($teamB->id(), $user->getId())['is_current']);
        $this->assertNull($this->membershipRow($teamA->id(), $user->getId())['is_current']);
    }

    public function testSiteAdminCannotChangeAnotherUsersDefaultTeam(): void
    {
        [$siteAdmin, $role] = $this->siteAdminInOwnTeam();
        [$user, $teamA, $teamB] = $this->userInTwoTeams();
        $this->login($siteAdmin);

        $this->submitUserForm($user, [
            'o-module-teams:Team' => [$teamA->id(), $teamB->id()],
            'o-module-teams:TeamRole' => [$teamA->id() => $role->id(), $teamB->id() => $role->id()],
            'o-module-teams:DefaultTeam' => $teamB->id(),
        ]);

        $this->assertSame(1, (int) $this->membershipRow($teamA->id(), $user->getId())['is_current']);
        $this->assertNull($this->membershipRow($teamB->id(), $user->getId())['is_current']);
    }

    public function testDefaultTeamUserIsNotAMemberOfIsIgnored(): void
    {
        [$user, $teamA, $teamB, $role] = $this->userInTwoTeams();
        $teamC = $this->createTeam();
        $this->clearEntityManager();

        $this->submitUserForm($user, [
            'o-module-teams:Team' => [$teamA->id(), $teamB->id()],
            'o-module-teams:TeamRole' => [$teamA->id() => $role->id(), $teamB->id() => $role->id()],
            'o-module-teams:DefaultTeam' => $teamC->id(),
        ]);

        $this->assertSame(1, (int) $this->membershipRow($teamA->id(), $user->getId())['is_current']);
        $this->assertNull($this->membershipRow($teamB->id(), $user->getId())['is_current']);
        $this->assertSame(0, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team_user WHERE user_id = ? AND team_id = ?',
            [$user->getId(), $teamC->id()]
        ));
    }

    public function testNonGlobalAdminCannotChangeMemberships(): void
    {
        [$siteAdmin, $role] = $this->siteAdminInOwnTeam();
        [$user, $team] = $this->userInTeam();
        $teamB = $this->createTeam();
        $this->clearEntityManager();
        $this->login($siteAdmin);

        $this->submitUserForm($user, [
            'o-module-teams:Team' => [$teamB->id()],
            'o-module-teams:TeamRole' => [$teamB->id() => $role->id()],
        ]);

        $this->assertSame(1, (int) $this->membershipRow($team->id(), $user->getId())['is_current']);
        $this->assertSame(0, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team_user WHERE user_id = ? AND team_id = ?',
            [$user->getId(), $teamB->id()]
        ));
    }

    /**
     * The -1 team sentinel on update resolves to a team named "<name>'s
     * team"; when one already exists, the user is added to it rather than to
     * a newly created team.
     */
    public function testUpdateWithNewTeamSentinelReusesExistingTeamOfSameName(): void
    {
        $this->createTeam("Mona's team");
        [$user, $team, $role] = $this->userInTeam('Mona');

        $this->submitUserForm($user, [
            'o:name' => 'Mona',
            'o-module-teams:Team' => [$team->id(), -1],
            'o-module-teams:TeamRole' => [$team->id() => $role->id(), -1 => $role->id()],
        ]);

        $personalTeamId = (int) $this->connection()->fetchOne(
            'SELECT id FROM team WHERE name = ?',
            ["Mona's team"]
        );
        $this->assertNotSame(0, $personalTeamId, 'A team with the personal name exists.');
        $membership = $this->membershipRow($personalTeamId, $user->getId());
        $this->assertSame($role->id(), (int) $membership['role_id']);
    }

    /**
     * Known bug: the update handler calls the nonexistent getId() method on
     * the API's team representation when the -1 sentinel creates a new
     * personal team, so the update errors unless a team with the personal
     * name already exists.
     */
    public function testKnownBugUpdateWithNewTeamSentinelForUnmatchedNameErrors(): void
    {
        [$user, $team, $role] = $this->userInTeam('Ned');

        $this->expectException(\Error::class);
        $this->expectExceptionMessage('getId');

        $this->submitUserForm($user, [
            'o:name' => 'Ned',
            'o-module-teams:Team' => [$team->id(), -1],
            'o-module-teams:TeamRole' => [$team->id() => $role->id(), -1 => $role->id()],
        ]);
    }

    /**
     * Submits the user edit form as the currently logged-in user.
     *
     * @param array $content The request content, with the Teams keys the
     *     form sends.
     */
    private function submitUserForm(User $user, array $content): void
    {
        $this->api()->update('users', $user->getId(), $content, [], ['isPartial' => true]);
        $this->clearEntityManager();
    }

    /**
     * Creates an editor who is a current member of team A and a plain member
     * of team B.
     *
     * @return array{0: User, 1: TeamRepresentation, 2: TeamRepresentation, 3: TeamRoleRepresentation}
     */
    private function userInTwoTeams(): array
    {
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $user = $this->createUser('editor');
        $this->addUserToTeam($user, $teamA, $role, true);
        $this->addUserToTeam($user, $teamB, $role);
        $this->clearEntityManager();

        return [$user, $teamA, $teamB, $role];
    }

    /**
     * Creates an editor, optionally named, who is a current member of one
     * team.
     *
     * @param string|null $name The editor's name; the personal-team name is
     *     derived from it.
     * @return array{0: User, 1: TeamRepresentation, 2: TeamRoleRepresentation}
     */
    private function userInTeam(?string $name = null): array
    {
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $team = $this->createTeam();
        $user = $this->createUser('editor', $name);
        $this->addUserToTeam($user, $team, $role, true);
        $this->clearEntityManager();

        return [$user, $team, $role];
    }

    /**
     * Creates a site admin who manages their own team.
     *
     * @return array{0: User, 1: TeamRoleRepresentation}
     */
    private function siteAdminInOwnTeam(): array
    {
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $team = $this->createTeam();
        $siteAdmin = $this->createUser('site_admin');
        $this->addUserToTeam($siteAdmin, $team, $role, true);
        $this->clearEntityManager();

        return [$siteAdmin, $role];
    }

    /**
     * @return array<string, mixed> The user's team_user row for the team.
     */
    private function membershipRow(int $teamId, int $userId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT team_id, user_id, role_id, is_current FROM team_user WHERE team_id = ? AND user_id = ?',
            [$teamId, $userId]
        );
        $this->assertIsArray($row, 'The user is a member of the team.');

        return $row;
    }
}
