<?php
namespace TeamsTest\Db;

use Laminas\View\Renderer\RendererInterface;
use Laminas\View\Resolver\ResolverInterface;
use Omeka\Entity\User;
use Teams\Api\Representation\TeamRepresentation;
use Teams\Api\Representation\TeamRoleRepresentation;
use Teams\Service\TeamPermissionChecker;
use Teams\View\Helper\RoleAuth;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Characterisation tests for the view helper Teams\View\Helper\RoleAuth,
 * and for where it agrees or disagrees with Teams\Service\TeamPermissionChecker,
 * which now answers every PHP authorization call site.
 *
 * These tests pin CURRENT behaviour, including behaviours that look wrong
 * (e.g. RoleAuth treats team update as global-admin-only while the checker
 * gates it on can_administer_team). They deliberately do NOT fix anything;
 * the expectations were derived from reading the code and re-checked against
 * the pinned output. If a behaviour is intended to change, the test should be
 * updated alongside the fix and the change called out in the PR.
 *
 * RoleAuth accepts add/update/delete with the domains resource/team/site/
 * team_user/role, without normalisation and without the create action.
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

    private function checker(): TeamPermissionChecker
    {
        return $this->getServiceLocator()->get(TeamPermissionChecker::class);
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
     * RoleAuth returns null (not false) when a permission is off.
     */
    public function testKnownBugRoleAuthReturnsNullWhenFlagIsOff(): void
    {
        $user = $this->loginAsMemberWithCurrentTeam($this->noPermissions);

        $this->assertNull($this->roleAuthFor($user)->teamAuthorized('add', 'resource'));
    }

    /*
     * RoleAuth: non-member and no-membership cases.
     */

    /**
     * RoleAuth returns false when the named team has no membership for
     * the user, even if the user has a different current team.
     */
    public function testNonMemberOfSuppliedTeamIsNotAuthorized(): void
    {
        $this->loginAsAdmin();
        $otherTeam = $this->createTeam();
        $user = $this->loginAsMemberWithCurrentTeam($this->allPermissions);

        $this->assertFalse($this->roleAuthFor($user)->teamAuthorized('add', 'resource', $otherTeam->id()));
    }

    /**
     * RoleAuth returns false when the user has no current team at all.
     */
    public function testUserWithNoCurrentTeamIsNotAuthorized(): void
    {
        $user = $this->createUser('editor');
        $this->login($user);
        $this->clearEntityManager();

        $this->assertFalse($this->roleAuthFor($user)->teamAuthorized('add', 'resource'));
    }

    /*
     * RoleAuth vs TeamPermissionChecker: agreement and disagreement.
     */

    /**
     * RoleAuth still treats team update as global-admin-only, while the
     * checker gates it on can_administer_team. A member with
     * can_administer_team is authorized by the checker and denied by
     * RoleAuth. (tp-2 retires RoleAuth and removes this pin.)
     */
    public function testRoleAuthStillDisagreesWithCheckerOnTeamUpdate(): void
    {
        $role = $this->createTeamRole(['can_administer_team' => 1]);
        $user = $this->loginAsMemberWithCurrentTeam($role);

        $this->assertTrue($this->checker()->isAllowed($user, 'update', 'team'));
        $this->assertFalse($this->roleAuthFor($user)->teamAuthorized('update', 'team'));
    }

    /**
     * RoleAuth and the checker both gate site update on can_administer_sites,
     * so they agree in both directions:
     * - can_administer_team=1, can_administer_sites=0: both deny (RoleAuth
     *   returns null for the explicit falsy flag, the checker false).
     * - can_administer_sites=1: both allow.
     */
    public function testRoleAuthAndCheckerAgreeOnSiteUpdate(): void
    {
        $role = $this->createTeamRole(['can_administer_team' => 1, 'can_administer_sites' => 0]);
        $user = $this->loginAsMemberWithCurrentTeam($role);
        $this->assertNull($this->roleAuthFor($user)->teamAuthorized('update', 'site'));
        $this->assertFalse($this->checker()->isAllowed($user, 'update', 'site'));

        $this->loginAsAdmin();
        $role = $this->createTeamRole(['can_administer_team' => 0, 'can_administer_sites' => 1]);
        $user = $this->loginAsMemberWithCurrentTeam($role);
        $this->assertTrue($this->roleAuthFor($user)->teamAuthorized('update', 'site'));
        $this->assertTrue($this->checker()->isAllowed($user, 'update', 'site'));
    }
}
