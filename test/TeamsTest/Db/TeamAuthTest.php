<?php
namespace TeamsTest\Db;

use Laminas\Log\Logger;
use Laminas\View\Renderer\RendererInterface;
use Laminas\View\Resolver\ResolverInterface;
use Omeka\Entity\User;
use Teams\Api\Representation\TeamRepresentation;
use Teams\Api\Representation\TeamRoleRepresentation;
use Teams\Mvc\Controller\Plugin\TeamAuth;
use Teams\View\Helper\RoleAuth;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Characterisation tests for the two team-authorization entry points:
 * the controller plugin Teams\Mvc\Controller\Plugin\TeamAuth and the view
 * helper Teams\View\Helper\RoleAuth.
 *
 * These tests pin CURRENT behaviour, including behaviours that look wrong
 * (e.g. TeamAuth gates site updates on can_administer_team while RoleAuth gates
 * them on can_administer_sites). They deliberately do NOT fix anything; the
 * expectations were derived from reading the code and re-checked against the
 * pinned output. If a behaviour is intended to change, the test should be
 * updated alongside the fix and the change called out in the PR.
 *
 * TeamAuth accepts the actions add/create/delete/update and the domains
 * resource/team/site/team_user/role (normalising team_resource/team_asset
 * to resource and team_site to site, and create to add). RoleAuth accepts
 * add/update/delete with the same domains but no normalisation and no
 * create action.
 */
class TeamAuthTest extends DbTestCase
{
    private TeamRepresentation $team;

    private TeamRoleRepresentation $allPermissions;

    private TeamRoleRepresentation $noPermissions;

    public function setUp(): void
    {
        parent::setUp();
        $this->team = $this->createTeam();
        $this->allPermissions = $this->createTeamRole(TeamRolePermissions::ALL);
        $this->noPermissions = $this->createTeamRole(TeamRolePermissions::NONE);
    }

    private function teamAuth(): TeamAuth
    {
        return new TeamAuth($this->entityManager(), new Logger());
    }

    /**
     * Builds a RoleAuth helper whose view reports the given user as identity.
     * RoleAuth reads the current user via $this->getView()->identity().
     *
     * @param User $user
     */
    private function roleAuthFor(User $user): RoleAuth
    {
        $view = new class($user) implements RendererInterface {
            private User $user;

            public function __construct(User $user)
            {
                $this->user = $user;
            }

            public function getEngine()
            {
                return null;
            }

            public function setResolver(ResolverInterface $resolver)
            {
                return $this;
            }

            public function render($nameOrModel, $values = null)
            {
                return '';
            }

            public function identity()
            {
                return $this->user;
            }
        };
        $helper = new RoleAuth($this->entityManager());
        $helper->setView($view);
        return $helper;
    }

    /**
     * Creates a user whose CURRENT team is $this->team with the given role,
     * logs in as them, and reloads state from the database.
     *
     * @param TeamRoleRepresentation $role
     * @return User
     */
    private function loginAsMemberWithCurrentTeam(TeamRoleRepresentation $role): User
    {
        $this->loginAsAdmin();
        $user = $this->createUser('editor');
        $this->addUserToTeam($user, $this->team, $role, true);
        $this->login($user);
        $this->clearEntityManager();
        return $user;
    }

    /**
     * Pins a TeamAuth answer for both flag states of the pair.
     *
     * @param string $action
     * @param string $domain
     * @param bool $flagOn Expected result with the team role granting every flag.
     * @param bool $flagOff Expected result with the team role granting no flag.
     */
    private function assertTeamAuthPair(string $action, string $domain, bool $flagOn, bool $flagOff): void
    {
        $user = $this->loginAsMemberWithCurrentTeam($this->allPermissions);
        $this->assertSame(
            $flagOn,
            $this->teamAuth()->teamAuthorized($user, $action, $domain),
            sprintf('flag on: %s %s', $action, $domain)
        );

        $user = $this->loginAsMemberWithCurrentTeam($this->noPermissions);
        $this->assertSame(
            $flagOff,
            $this->teamAuth()->teamAuthorized($user, $action, $domain),
            sprintf('flag off: %s %s', $action, $domain)
        );
    }

    /**
     * Pins a RoleAuth answer for both flag states of the pair.
     *
     * @param string $action add|update|delete (no create).
     * @param string $domain
     * @param bool $flagOn Expected result with the team role granting every flag.
     * @param bool|null $flagOff Expected result with the team role granting no flag.
     *   A flag that stores an explicit falsy value as NULL yields null.
     */
    private function assertRoleAuthPair(string $action, string $domain, bool $flagOn, $flagOff): void
    {
        $user = $this->loginAsMemberWithCurrentTeam($this->allPermissions);
        $this->assertSame(
            $flagOn,
            $this->roleAuthFor($user)->teamAuthorized($action, $domain),
            sprintf('flag on: %s %s', $action, $domain)
        );

        $user = $this->loginAsMemberWithCurrentTeam($this->noPermissions);
        $this->assertSame(
            $flagOff,
            $this->roleAuthFor($user)->teamAuthorized($action, $domain),
            sprintf('flag off: %s %s', $action, $domain)
        );
    }

    /*
     * TeamAuth: every action/domain pair, flag on vs off.
     */

    public function testTeamAuthResourceAddIsGatedOnCanAddItems(): void
    {
        $this->assertTeamAuthPair('add', 'resource', true, false);
    }

    public function testTeamAuthResourceCreateIsGatedOnCanAddItemsAndBecomesAdd(): void
    {
        $this->assertTeamAuthPair('create', 'resource', true, false);
    }

    public function testTeamAuthResourceUpdateIsGatedOnCanModifyResources(): void
    {
        $this->assertTeamAuthPair('update', 'resource', true, false);
    }

    public function testTeamAuthResourceDeleteIsGatedOnCanDeleteResources(): void
    {
        $this->assertTeamAuthPair('delete', 'resource', true, false);
    }

    public function testTeamAuthTeamAddIsDeniedToNonAdmins(): void
    {
        $this->assertTeamAuthPair('add', 'team', false, false);
    }

    public function testTeamAuthTeamCreateIsDeniedToNonAdmins(): void
    {
        $this->assertTeamAuthPair('create', 'team', false, false);
    }

    /**
     * Pins the (surprising) current behaviour: TeamAuth gates team update on
     * can_administer_team, not on an admin-only check — unlike RoleAuth.
     */
    public function testTeamAuthTeamUpdateIsGatedOnCanAddUsers(): void
    {
        $this->assertTeamAuthPair('update', 'team', true, false);
    }

    public function testTeamAuthTeamDeleteIsDeniedToNonAdmins(): void
    {
        $this->assertTeamAuthPair('delete', 'team', false, false);
    }

    /**
     * Pins current behaviour: the site branch is commented out in TeamAuth,
     * so site actions never authorise.
     */
    public function testTeamAuthSiteAddIsDeniedToNonAdmins(): void
    {
        $this->assertTeamAuthPair('add', 'site', false, false);
    }

    public function testTeamAuthSiteCreateIsDeniedToNonAdmins(): void
    {
        $this->assertTeamAuthPair('create', 'site', false, false);
    }

    /**
     * Known bug: the site branch of TeamAuth is commented out, so a site
     * update is authorised via can_administer_team instead of can_administer_sites.
     */
    public function testKnownBugTeamAuthSiteUpdateUsesCanAddUsersInsteadOfCanAddSitePages(): void
    {
        $this->assertTeamAuthPair('update', 'site', true, false);
    }

    public function testTeamAuthSiteDeleteIsDeniedToNonAdmins(): void
    {
        $this->assertTeamAuthPair('delete', 'site', false, false);
    }

    public function testTeamAuthTeamUserAddIsGatedOnCanAddUsers(): void
    {
        $this->assertTeamAuthPair('add', 'team_user', true, false);
    }

    public function testTeamAuthTeamUserCreateIsGatedOnCanAddUsersAndBecomesAdd(): void
    {
        $this->assertTeamAuthPair('create', 'team_user', true, false);
    }

    public function testTeamAuthTeamUserUpdateIsGatedOnCanAddUsers(): void
    {
        $this->assertTeamAuthPair('update', 'team_user', true, false);
    }

    /**
     * Known bug: the delete branch forces an admin check, then the team_user
     * branch overwrites it with can_administer_team, so team_user delete is authorised
     * by can_administer_team rather than being admin-only.
     */
    public function testKnownBugTeamAuthTeamUserDeleteIsGatedOnCanAddUsers(): void
    {
        $this->assertTeamAuthPair('delete', 'team_user', true, false);
    }

    public function testTeamAuthRoleAddIsDeniedToNonAdmins(): void
    {
        $this->assertTeamAuthPair('add', 'role', false, false);
    }

    public function testTeamAuthRoleCreateIsDeniedToNonAdmins(): void
    {
        $this->assertTeamAuthPair('create', 'role', false, false);
    }

    /**
     * Known bug: the update branch sets can_administer_team, but the role branch
     * overwrites it with an admin check, so role update is denied to
     * non-admins even when can_administer_team is granted.
     */
    public function testKnownBugTeamAuthRoleUpdateIgnoresCanAddUsers(): void
    {
        $this->assertTeamAuthPair('update', 'role', false, false);
    }

    public function testTeamAuthRoleDeleteIsDeniedToNonAdmins(): void
    {
        $this->assertTeamAuthPair('delete', 'role', false, false);
    }

    /*
     * TeamAuth: global admin and non-member.
     */

    /**
     * Global admins are authorized for every action/domain pair, and the
     * supplied team is never consulted.
     */
    public function testGlobalAdminIsAuthorizedForEveryPair(): void
    {
        $admin = $this->currentUser();
        $pairs = [
            ['add', 'resource'], ['create', 'resource'], ['update', 'resource'], ['delete', 'resource'],
            ['add', 'team'], ['create', 'team'], ['update', 'team'], ['delete', 'team'],
            ['add', 'site'], ['create', 'site'], ['update', 'site'], ['delete', 'site'],
            ['add', 'team_user'], ['create', 'team_user'], ['update', 'team_user'], ['delete', 'team_user'],
            ['add', 'role'], ['create', 'role'], ['update', 'role'], ['delete', 'role'],
        ];
        foreach ($pairs as [$action, $domain]) {
            $this->assertTrue(
                $this->teamAuth()->teamAuthorized($admin, $action, $domain, 999999),
                sprintf('%s %s', $action, $domain)
            );
        }
    }

    /**
     * Both helpers return false when the named team has no membership for
     * the user, even if the user has a different current team.
     */
    public function testNonMemberOfSuppliedTeamIsNotAuthorized(): void
    {
        $this->loginAsAdmin();
        $otherTeam = $this->createTeam();
        $user = $this->loginAsMemberWithCurrentTeam($this->allPermissions);

        $this->assertFalse($this->teamAuth()->teamAuthorized($user, 'add', 'resource', $otherTeam->id()));
        $this->assertFalse($this->roleAuthFor($user)->teamAuthorized('add', 'resource', $otherTeam->id()));
    }

    /**
     * Both helpers return false when the user has no current team at all.
     */
    public function testUserWithNoCurrentTeamIsNotAuthorized(): void
    {
        $user = $this->createUser('editor');
        $this->login($user);
        $this->clearEntityManager();

        $this->assertFalse($this->teamAuth()->teamAuthorized($user, 'add', 'resource'));
        $this->assertFalse($this->roleAuthFor($user)->teamAuthorized('add', 'resource'));
    }

    /*
     * RoleAuth: every action/domain pair it supports, flag on vs off.
     * (create is not a supported action; it throws InvalidArgumentException.)
     */

    public function testRoleAuthResourceAddIsGatedOnCanAddItems(): void
    {
        $this->assertRoleAuthPair('add', 'resource', true, null);
    }

    public function testRoleAuthResourceUpdateIsGatedOnCanModifyResources(): void
    {
        $this->assertRoleAuthPair('update', 'resource', true, null);
    }

    public function testRoleAuthResourceDeleteIsGatedOnCanDeleteResources(): void
    {
        $this->assertRoleAuthPair('delete', 'resource', true, null);
    }

    public function testRoleAuthTeamAddIsDeniedToNonAdmins(): void
    {
        $this->assertRoleAuthPair('add', 'team', false, false);
    }

    public function testRoleAuthTeamUpdateIsDeniedToNonAdmins(): void
    {
        $this->assertRoleAuthPair('update', 'team', false, false);
    }

    public function testRoleAuthTeamDeleteIsDeniedToNonAdmins(): void
    {
        $this->assertRoleAuthPair('delete', 'team', false, false);
    }

    public function testRoleAuthSiteAddIsDeniedToNonAdmins(): void
    {
        $this->assertRoleAuthPair('add', 'site', false, false);
    }

    public function testRoleAuthSiteUpdateIsGatedOnCanAddSitePages(): void
    {
        $this->assertRoleAuthPair('update', 'site', true, null);
    }

    public function testRoleAuthSiteDeleteIsDeniedToNonAdmins(): void
    {
        $this->assertRoleAuthPair('delete', 'site', false, false);
    }

    public function testRoleAuthTeamUserAddIsGatedOnCanAddUsers(): void
    {
        $this->assertRoleAuthPair('add', 'team_user', true, null);
    }

    public function testRoleAuthTeamUserUpdateIsGatedOnCanAddUsers(): void
    {
        $this->assertRoleAuthPair('update', 'team_user', true, null);
    }

    public function testRoleAuthTeamUserDeleteIsGatedOnCanAddUsers(): void
    {
        $this->assertRoleAuthPair('delete', 'team_user', true, null);
    }

    public function testRoleAuthRoleAddIsDeniedToNonAdmins(): void
    {
        $this->assertRoleAuthPair('add', 'role', false, false);
    }

    public function testRoleAuthRoleUpdateIsDeniedToNonAdmins(): void
    {
        $this->assertRoleAuthPair('update', 'role', false, false);
    }

    public function testRoleAuthRoleDeleteIsDeniedToNonAdmins(): void
    {
        $this->assertRoleAuthPair('delete', 'role', false, false);
    }

    /*
     * Known bug: explicit falsy flags stored as NULL.
     */

    /**
     * Known bug: TeamRoleAdapter stores an explicit 0 flag as NULL, so
     * RoleAuth returns null (not false) when a permission is off; TeamAuth
     * masks the null to false.
     */
    public function testKnownBugRoleAuthReturnsNullWhenFlagIsOff(): void
    {
        $user = $this->loginAsMemberWithCurrentTeam($this->noPermissions);

        $this->assertNull($this->roleAuthFor($user)->teamAuthorized('add', 'resource'));
        $this->assertFalse($this->teamAuth()->teamAuthorized($user, 'add', 'resource'));
    }

    /*
     * RoleAuth vs TeamAuth: where they disagree.
     */

    /**
     * TeamAuth gates team update on can_administer_team; RoleAuth treats team
     * update as global-admin-only. A member with can_administer_team is authorized
     * by TeamAuth and denied by RoleAuth.
     */
    public function testRoleAuthAndTeamAuthDisagreeOnTeamUpdate(): void
    {
        $role = $this->createTeamRole(['can_administer_team' => 1]);
        $user = $this->loginAsMemberWithCurrentTeam($role);

        $this->assertTrue($this->teamAuth()->teamAuthorized($user, 'update', 'team'));
        $this->assertFalse($this->roleAuthFor($user)->teamAuthorized('update', 'team'));
    }

    /**
     * TeamAuth gates site update on can_administer_team; RoleAuth gates it on
     * can_administer_sites. Both directions disagree:
     * - can_administer_team=1, can_administer_sites=0: TeamAuth allows, RoleAuth denies.
     * - can_administer_team=0, can_administer_sites=1: TeamAuth denies, RoleAuth allows.
     */
    public function testRoleAuthAndTeamAuthDisagreeOnSiteUpdate(): void
    {
        $role = $this->createTeamRole(['can_administer_team' => 1, 'can_administer_sites' => 0]);
        $user = $this->loginAsMemberWithCurrentTeam($role);
        $this->assertTrue($this->teamAuth()->teamAuthorized($user, 'update', 'site'));
        $this->assertNull($this->roleAuthFor($user)->teamAuthorized('update', 'site'));

        $this->loginAsAdmin();
        $role = $this->createTeamRole(['can_administer_team' => 0, 'can_administer_sites' => 1]);
        $user = $this->loginAsMemberWithCurrentTeam($role);
        $this->assertFalse($this->teamAuth()->teamAuthorized($user, 'update', 'site'));
        $this->assertTrue($this->roleAuthFor($user)->teamAuthorized('update', 'site'));
    }
}
