<?php
namespace TeamsTest\Db;

use Omeka\Api\Representation\UserRepresentation;
use Omeka\Settings\UserSettings;
use PHPUnit\Framework\Error\Warning;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Team memberships written by Module::userCreate(), which runs on the users
 * API create and reads the Teams keys the user form submits:
 * o-module-teams:Team (submitted team ids, -1 for a new personal team),
 * o-module-teams:TeamRole (team role id by submitted team id),
 * o-module-teams:DefaultTeam (one submitted team id, -1, or the blank 0),
 * and update_default_sites.
 */
class UserCreateTeamsTest extends DbTestCase
{
    public function testCreateAddsMembershipWithSubmittedRole(): void
    {
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $team = $this->createTeam();
        $this->clearEntityManager();

        $userId = $this->createUserViaForm('Alice', [$team->id()], [$team->id() => $role->id()], $team->id());

        $membership = $this->membershipRow($team->id(), $userId);
        $this->assertSame($role->id(), (int) $membership['role_id']);
    }

    public function testCreateMarksOnlyDefaultTeamAsCurrent(): void
    {
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $this->clearEntityManager();

        $userId = $this->createUserViaForm('Bob', [$teamA->id(), $teamB->id()],
            [$teamA->id() => $role->id(), $teamB->id() => $role->id()], $teamB->id());

        $this->assertSame(1, (int) $this->membershipRow($teamB->id(), $userId)['is_current']);
        $this->assertNull($this->membershipRow($teamA->id(), $userId)['is_current']);
    }

    public function testCreateWithNewTeamSentinelCreatesPersonalTeamAndMakesItCurrent(): void
    {
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $this->clearEntityManager();

        $userId = $this->createUserViaForm('Dana', [-1], [-1 => $role->id()], -1);

        $teamRow = $this->connection()->fetchAssociative(
            'SELECT id, name, description FROM team WHERE name = ?',
            ["Dana's team"]
        );
        $this->assertIsArray($teamRow, 'The personal team was created.');
        $this->assertSame("Dana's team", $teamRow['name']);
        $this->assertSame('A team automatically generated for new user Dana', $teamRow['description']);
        $membership = $this->membershipRow((int) $teamRow['id'], $userId);
        $this->assertSame($role->id(), (int) $membership['role_id']);
        $this->assertSame(1, (int) $membership['is_current']);
    }

    public function testCreateWithNewTeamSentinelReusesExistingTeamOfSameName(): void
    {
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $personal = $this->createTeam("Eve's team");
        $this->clearEntityManager();

        $userId = $this->createUserViaForm('Eve', [-1], [-1 => $role->id()], $personal->id());

        $this->assertSame(1, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team WHERE name = ?',
            ["Eve's team"]
        ));
        $membership = $this->membershipRow($personal->id(), $userId);
        $this->assertSame($role->id(), (int) $membership['role_id']);
        $this->assertSame(1, (int) $membership['is_current']);
    }

    /**
     * Known bug: when a team with the personal name already exists, the -1
     * default-team sentinel is never resolved to a real team id, so the
     * handler looks up team -1 and calls setCurrent() on null, erroring
     * after the membership was already written.
     */
    public function testKnownBugCreateWithNewTeamSentinelForExistingTeamAndDefaultSentinelErrors(): void
    {
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $this->createTeam("Frank's team");
        $this->clearEntityManager();

        $this->expectException(\Error::class);
        $this->expectExceptionMessage('setCurrent');

        $this->createUserViaForm('Frank', [-1], [-1 => $role->id()], -1);
    }

    public function testSiteAdminWhoseTeamRoleCanAddUsersAddsMembership(): void
    {
        $role = $this->createTeamRole(['can_add_users' => 1] + TeamRolePermissions::NONE);
        $team = $this->createTeam();
        $siteAdmin = $this->createUser('site_admin');
        $this->addUserToTeam($siteAdmin, $team, $role, true);
        $this->clearEntityManager();
        $this->login($siteAdmin);

        $userId = $this->createUserViaForm('Gina', [$team->id()], [$team->id() => $role->id()], $team->id());

        $membership = $this->membershipRow($team->id(), $userId);
        $this->assertSame($role->id(), (int) $membership['role_id']);
        $this->assertSame(1, (int) $membership['is_current']);
    }

    /**
     * The form's blank default-team option submits 0, so no default team is
     * recorded for a user whose team role lacks can_add_users.
     */
    public function testSiteAdminWhoseTeamRoleCannotAddUsersDoesNotAddMembership(): void
    {
        $role = $this->createTeamRole(TeamRolePermissions::NONE);
        $team = $this->createTeam();
        $siteAdmin = $this->createUser('site_admin');
        $this->addUserToTeam($siteAdmin, $team, $role, true);
        $this->clearEntityManager();
        $this->login($siteAdmin);

        $userId = $this->createUserViaForm('Hana', [$team->id()], [$team->id() => $role->id()], 0);

        $this->assertSame(0, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team_user WHERE user_id = ?',
            [$userId]
        ));
        $this->assertSame(1, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM user WHERE id = ?',
            [$userId]
        ));
    }

    /**
     * Known bug: a non-global admin's authority is read from their own
     * team_user row without a null check, so submitting a team they are not
     * a member of errors instead of being denied.
     */
    public function testKnownBugSiteAdminAddingUserToTeamTheyAreNotInErrors(): void
    {
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $siteAdmin = $this->createUser('site_admin');
        $this->addUserToTeam($siteAdmin, $teamA, $role, true);
        $this->clearEntityManager();
        $this->login($siteAdmin);

        $this->expectException(\Error::class);
        $this->expectExceptionMessage('getRole');

        $this->createUserViaForm('Ivan', [$teamB->id()], [$teamB->id() => $role->id()], $teamB->id());
    }

    /**
     * Known bug: the handler reads the Teams form keys without isset guards,
     * so creating a user without them aborts with an "Undefined array key"
     * PHP warning after the user row itself was already created.
     *
     * PHPUnit 9.6 deprecates expectWarning() and this suite fails on test
     * warnings, so the converted warning exception is caught directly.
     */
    public function testKnownBugCreateWithoutTeamKeysWarns(): void
    {
        try {
            $this->api()->create('users', [
                'o:email' => 'june@example.com',
                'o:name' => 'June',
                'o:role' => 'editor',
                'o:is_active' => true,
            ]);
            $this->fail('Expected the create to abort with a PHP warning.');
        } catch (Warning $e) {
            $this->assertStringContainsString('o-module-teams:Team', $e->getMessage());
        }

        $this->assertSame(1, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM user WHERE email = ?',
            ['june@example.com']
        ));
    }

    /**
     * update_default_sites makes SitePermissionManager write the user's
     * default_item_sites setting to the site ids of the user's current team.
     */
    public function testCreateWithUpdateDefaultSitesSetsDefaultItemSites(): void
    {
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $team = $this->createTeam();
        $site = $this->createSite([$team->id()]);
        $this->clearEntityManager();

        $userId = $this->createUserViaForm('Karl', [$team->id()], [$team->id() => $role->id()], $team->id(), true);

        $userSettings = $this->userSettings();
        $userSettings->setTargetId($userId);
        $this->assertSame([$site->id()], $userSettings->get('default_item_sites'));
    }

    /**
     * Creates a user through the API, as the user form does.
     *
     * @param array $teamIds Submitted team ids (-1 for a new personal team).
     * @param array $roleIdsByTeamId Team role id by submitted team id.
     * @param int|string $defaultTeamId Submitted default team id.
     * @return int The new user's id.
     */
    private function createUserViaForm(string $name, array $teamIds, array $roleIdsByTeamId, $defaultTeamId, bool $updateDefaultSites = false): int
    {
        $content = $this->api()->create('users', [
            'o:email' => strtolower($name) . '@example.com',
            'o:name' => $name,
            'o:role' => 'editor',
            'o:is_active' => true,
            'o-module-teams:Team' => $teamIds,
            'o-module-teams:TeamRole' => $roleIdsByTeamId,
            'o-module-teams:DefaultTeam' => $defaultTeamId,
            'update_default_sites' => $updateDefaultSites,
        ])->getContent();
        assert($content instanceof UserRepresentation);

        return $content->id();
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

    private function userSettings(): UserSettings
    {
        return $this->getServiceLocator()->get('Omeka\Settings\User');
    }
}
