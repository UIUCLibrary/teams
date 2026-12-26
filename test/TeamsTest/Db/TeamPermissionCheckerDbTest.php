<?php
namespace TeamsTest\Db;

use Omeka\Entity\User;
use Teams\Api\Representation\TeamRepresentation;
use Teams\Api\Representation\TeamRoleRepresentation;
use Teams\Service\TeamPermissionChecker;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * DB-tier tests for the approved policy table enforced by
 * Teams\Service\TeamPermissionChecker, with real users, teams and roles.
 *
 * Every cell of the table is pinned against a member whose role grants
 * every flag (allowed only for the flag cells) and against a member whose
 * role grants no flag (denied everywhere). The action and domain aliases,
 * the global-admin bypass, the explicit-team-id membership requirement and
 * the current-team fallback (first-joined membership when no membership is
 * marked current) are pinned separately.
 */
class TeamPermissionCheckerDbTest extends DbTestCase
{
    private TeamPermissionChecker $checker;

    private TeamRepresentation $team;

    private TeamRoleRepresentation $allPermissions;

    private TeamRoleRepresentation $noPermissions;

    public function setUp(): void
    {
        parent::setUp();
        $this->checker = $this->getServiceLocator()->get(TeamPermissionChecker::class);
        $this->team = $this->createTeam();
        $this->allPermissions = $this->createTeamRole(TeamRolePermissions::ALL);
        $this->noPermissions = $this->createTeamRole(TeamRolePermissions::NONE);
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
     * The flag cells: a member whose role grants every flag is allowed, and
     * the same pairs are denied with a role granting no flag.
     */
    public function testFlagCellsFollowTheRoleFlags(): void
    {
        $flagCells = [
            ['add', 'resource'],
            ['update', 'resource'],
            ['delete', 'resource'],
            ['add', 'site'],
            ['update', 'site'],
            ['delete', 'site'],
            ['update', 'team'],
            ['add', 'team_user'],
            ['update', 'team_user'],
            ['delete', 'team_user'],
        ];
        foreach ($flagCells as [$action, $domain]) {
            $user = $this->loginAsMemberWithCurrentTeam($this->allPermissions);
            $this->assertTrue(
                $this->checker->isAllowed($user, $action, $domain),
                sprintf('flag on: %s %s', $action, $domain)
            );

            $user = $this->loginAsMemberWithCurrentTeam($this->noPermissions);
            $this->assertFalse(
                $this->checker->isAllowed($user, $action, $domain),
                sprintf('flag off: %s %s', $action, $domain)
            );
        }
    }

    /**
     * The global_admin cells: denied to members even when their role
     * grants every flag.
     */
    public function testGlobalAdminCellsDenyMembers(): void
    {
        $adminCells = [
            ['add', 'team'],
            ['delete', 'team'],
            ['add', 'role'],
            ['update', 'role'],
            ['delete', 'role'],
        ];
        foreach ($adminCells as [$action, $domain]) {
            $user = $this->loginAsMemberWithCurrentTeam($this->allPermissions);
            $this->assertFalse(
                $this->checker->isAllowed($user, $action, $domain),
                sprintf('%s %s', $action, $domain)
            );
        }
    }

    /**
     * With a role granting no flag, every action/domain pair is denied.
     */
    public function testNoPermissionsRoleIsDeniedEveryPair(): void
    {
        $user = $this->loginAsMemberWithCurrentTeam($this->noPermissions);
        foreach (TeamPermissionChecker::DOMAINS as $domain) {
            foreach (TeamPermissionChecker::ACTIONS as $action) {
                $this->assertFalse(
                    $this->checker->isAllowed($user, $action, $domain),
                    sprintf('%s %s', $action, $domain)
                );
            }
        }
    }

    /**
     * The create action behaves like add in every domain.
     */
    public function testCreateBehavesLikeAdd(): void
    {
        $user = $this->loginAsMemberWithCurrentTeam($this->allPermissions);
        foreach (TeamPermissionChecker::DOMAINS as $domain) {
            $this->assertSame(
                $this->checker->isAllowed($user, 'add', $domain),
                $this->checker->isAllowed($user, 'create', $domain),
                sprintf('create vs add: %s', $domain)
            );
        }
    }

    /**
     * The team_* resource and site domain spellings behave like their
     * canonical domains.
     */
    public function testDomainAliasesBehaveLikeTheirCanonicalDomains(): void
    {
        $user = $this->loginAsMemberWithCurrentTeam($this->allPermissions);

        $resourceAliases = [
            'team_resource',
            'team-resource',
            'team_resource_template',
            'team-resource-template',
            'team_asset',
            'team-asset',
        ];
        foreach ($resourceAliases as $alias) {
            foreach (TeamPermissionChecker::ACTIONS as $action) {
                $this->assertSame(
                    $this->checker->isAllowed($user, $action, 'resource'),
                    $this->checker->isAllowed($user, $action, $alias),
                    sprintf('%s vs resource: %s', $alias, $action)
                );
            }
        }

        foreach (['team_site', 'team-site'] as $alias) {
            foreach (TeamPermissionChecker::ACTIONS as $action) {
                $this->assertSame(
                    $this->checker->isAllowed($user, $action, 'site'),
                    $this->checker->isAllowed($user, $action, $alias),
                    sprintf('%s vs site: %s', $alias, $action)
                );
            }
        }
    }

    /**
     * A global admin is allowed for every action/domain pair, whether an
     * explicit (non-existent) team id is supplied or not: the bypass comes
     * before any membership lookup.
     */
    public function testGlobalAdminIsAllowedForEveryPair(): void
    {
        $this->loginAsAdmin();
        $admin = $this->currentUser();
        foreach (TeamPermissionChecker::DOMAINS as $domain) {
            foreach (TeamPermissionChecker::ACTIONS as $action) {
                $this->assertTrue(
                    $this->checker->isAllowed($admin, $action, $domain),
                    sprintf('no team id: %s %s', $action, $domain)
                );
                $this->assertTrue(
                    $this->checker->isAllowed($admin, $action, $domain, 999999),
                    sprintf('non-existent team id: %s %s', $action, $domain)
                );
            }
        }
    }

    /**
     * An explicit team id requires membership in that team: a member of
     * team A is denied for team B's id and allowed for team A's id.
     */
    public function testExplicitTeamIdRequiresMembershipInThatTeam(): void
    {
        $this->loginAsAdmin();
        $otherTeam = $this->createTeam();
        $user = $this->loginAsMemberWithCurrentTeam($this->allPermissions);

        $this->assertTrue($this->checker->isAllowed($user, 'add', 'resource', $this->team->id()));
        $this->assertFalse($this->checker->isAllowed($user, 'add', 'resource', $otherTeam->id()));
    }

    /**
     * A user with no memberships at all is denied every pair.
     */
    public function testUserWithNoMembershipsIsDenied(): void
    {
        $user = $this->createUser('editor');
        $this->login($user);
        $this->clearEntityManager();

        foreach (TeamPermissionChecker::DOMAINS as $domain) {
            foreach (TeamPermissionChecker::ACTIONS as $action) {
                $this->assertFalse(
                    $this->checker->isAllowed($user, $action, $domain),
                    sprintf('%s %s', $action, $domain)
                );
            }
        }
    }

    /**
     * A member whose memberships are none marked current is judged on the
     * first-joined membership: the role of that team decides.
     */
    public function testWithoutCurrentRowTheFirstJoinedTeamRoleDecides(): void
    {
        $this->loginAsAdmin();
        $user = $this->createUser('editor');
        $this->addUserToTeam($user, $this->team, $this->allPermissions);
        $this->login($user);
        $this->clearEntityManager();
        $this->assertTrue($this->checker->isAllowed($user, 'add', 'resource'));

        $this->loginAsAdmin();
        $user = $this->createUser('editor');
        $this->addUserToTeam($user, $this->team, $this->noPermissions);
        $this->login($user);
        $this->clearEntityManager();
        $this->assertFalse($this->checker->isAllowed($user, 'add', 'resource'));
    }

    /**
     * A user with memberships in two teams, neither current: the
     * first-joined team's role decides, not the other team's.
     */
    public function testWithTwoNonCurrentMembershipsTheFirstJoinedTeamDecides(): void
    {
        $this->loginAsAdmin();
        $firstTeam = $this->createTeam();
        $secondTeam = $this->createTeam();

        // First team grants nothing: denied despite the second team's full role.
        $user = $this->createUser('editor');
        $this->addUserToTeam($user, $firstTeam, $this->noPermissions);
        $this->addUserToTeam($user, $secondTeam, $this->allPermissions);
        $this->login($user);
        $this->clearEntityManager();
        $this->assertFalse($this->checker->isAllowed($user, 'add', 'resource'));

        // First team grants everything: allowed despite the second team's empty role.
        $this->loginAsAdmin();
        $user = $this->createUser('editor');
        $this->addUserToTeam($user, $firstTeam, $this->allPermissions);
        $this->addUserToTeam($user, $secondTeam, $this->noPermissions);
        $this->login($user);
        $this->clearEntityManager();
        $this->assertTrue($this->checker->isAllowed($user, 'add', 'resource'));
    }
}
