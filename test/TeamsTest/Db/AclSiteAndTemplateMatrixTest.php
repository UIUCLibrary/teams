<?php

namespace TeamsTest\Db;

use Laminas\ServiceManager\ServiceManager;
use Omeka\Entity\Site;
use Omeka\Entity\User;
use Omeka\Permissions\Acl;
use Omeka\Service\AclFactory;
use PHPUnit\Framework\Error\Warning;
use Teams\Api\Representation\TeamRepresentation;
use Teams\Api\Representation\TeamRoleRepresentation;
use Teams\Module;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Pins the ACL verdicts Teams registers for core roles over resource
 * templates, assets, sites and site pages.
 *
 * Same shape as AclResourceMatrixTest: for each core role, resource,
 * privilege (create/update/delete) and team role (every flag set, no flag
 * set) the expected verdicts are constants captured from the current code.
 * "create" is checked against the API adapter class (the check the API makes
 * for creates) and "update"/"delete" against the entity itself.
 *
 * What the captured values say about the current code:
 *
 * - Resource templates and assets gate on the item flags: can_add_items for
 *   create, can_modify_resources / can_delete_resources for update/delete.
 * - Sites and site pages gate entirely on can_administer_sites, including
 *   create, update and delete of the site itself.
 * - Assets can never be updated or deleted through the Teams assertion:
 *   TeamRolePermissionAssertion::isResourceInTeam() has no branch for
 *   Omeka\Entity\Asset, so it returns false and the rule denies even for a
 *   member of the team that holds the asset via team_asset rows. Every
 *   assets|update and assets|delete row is false.
 * - At the adapter level, a site/site-page create for a role whose Teams
 *   allow-rule assertion fails (team role without can_administer_sites, or no
 *   current team) falls through to core's unasserted allow(null,
 *   [SiteAdapter, SitePageAdapter], ...) and passes; only site_admin is
 *   blocked, by Teams' deny-with-negated-assertion. Entity-level create and
 *   the API's own entity check still stop the actual request.
 * - Teams registers nothing for researcher, so those rows are core verdicts:
 *   on a team whose role has can_administer_sites, CoreProjectionSync has
 *   mirrored an admin site_permission, and core's site rules let the
 *   researcher update the site and update/delete its pages; deleting the
 *   site itself needs core's OwnsEntityAssertion and fails.
 *
 * With no current team, everything Teams polices is denied, except the
 * site/site-page adapter create check described above.
 */
class AclSiteAndTemplateMatrixTest extends DbTestCase
{
    private const CORE_ROLES = ['editor', 'site_admin', 'author', 'reviewer', 'researcher'];

    /**
     * API resource name => [ACL resource id of the API adapter, entity class].
     */
    private const RESOURCES = [
        'resource_templates' => ['Omeka\Api\Adapter\ResourceTemplateAdapter', 'Omeka\Entity\ResourceTemplate'],
        'assets' => ['Omeka\Api\Adapter\AssetAdapter', 'Omeka\Entity\Asset'],
        'sites' => ['Omeka\Api\Adapter\SiteAdapter', 'Omeka\Entity\Site'],
        'site_pages' => ['Omeka\Api\Adapter\SitePageAdapter', 'Omeka\Entity\SitePage'],
    ];

    private const PRIVILEGES = ['create', 'update', 'delete'];

    /**
     * Verdicts for a current member of the resource's team, keyed
     * "core role|resource|privilege|team role flags".
     */
    private const EXPECTED_IN_TEAM = [
        'editor|resource_templates|create|all' => true,
        'editor|resource_templates|update|all' => true,
        'editor|resource_templates|delete|all' => true,
        'editor|assets|create|all' => true,
        'editor|assets|update|all' => false,
        'editor|assets|delete|all' => false,
        'editor|sites|create|all' => true,
        'editor|sites|update|all' => true,
        'editor|sites|delete|all' => true,
        'editor|site_pages|create|all' => true,
        'editor|site_pages|update|all' => true,
        'editor|site_pages|delete|all' => true,

        'site_admin|resource_templates|create|all' => true,
        'site_admin|resource_templates|update|all' => true,
        'site_admin|resource_templates|delete|all' => true,
        'site_admin|assets|create|all' => true,
        'site_admin|assets|update|all' => false,
        'site_admin|assets|delete|all' => false,
        'site_admin|sites|create|all' => true,
        'site_admin|sites|update|all' => true,
        'site_admin|sites|delete|all' => true,
        'site_admin|site_pages|create|all' => true,
        'site_admin|site_pages|update|all' => true,
        'site_admin|site_pages|delete|all' => true,

        'author|resource_templates|create|all' => true,
        'author|resource_templates|update|all' => true,
        'author|resource_templates|delete|all' => true,
        'author|assets|create|all' => true,
        'author|assets|update|all' => false,
        'author|assets|delete|all' => false,
        'author|sites|create|all' => true,
        'author|sites|update|all' => true,
        'author|sites|delete|all' => true,
        'author|site_pages|create|all' => true,
        'author|site_pages|update|all' => true,
        'author|site_pages|delete|all' => true,

        'reviewer|resource_templates|create|all' => true,
        'reviewer|resource_templates|update|all' => true,
        'reviewer|resource_templates|delete|all' => true,
        'reviewer|assets|create|all' => true,
        'reviewer|assets|update|all' => false,
        'reviewer|assets|delete|all' => false,
        'reviewer|sites|create|all' => true,
        'reviewer|sites|update|all' => true,
        'reviewer|sites|delete|all' => true,
        'reviewer|site_pages|create|all' => true,
        'reviewer|site_pages|update|all' => true,
        'reviewer|site_pages|delete|all' => true,

        'researcher|resource_templates|create|all' => false,
        'researcher|resource_templates|update|all' => false,
        'researcher|resource_templates|delete|all' => false,
        'researcher|assets|create|all' => false,
        'researcher|assets|update|all' => false,
        'researcher|assets|delete|all' => false,
        'researcher|sites|create|all' => true,
        'researcher|sites|update|all' => true,
        'researcher|sites|delete|all' => false,
        'researcher|site_pages|create|all' => true,
        'researcher|site_pages|update|all' => true,
        'researcher|site_pages|delete|all' => true,

        'editor|resource_templates|create|none' => false,
        'editor|resource_templates|update|none' => false,
        'editor|resource_templates|delete|none' => false,
        'editor|assets|create|none' => false,
        'editor|assets|update|none' => false,
        'editor|assets|delete|none' => false,
        'editor|sites|create|none' => true,
        'editor|sites|update|none' => false,
        'editor|sites|delete|none' => false,
        'editor|site_pages|create|none' => true,
        'editor|site_pages|update|none' => false,
        'editor|site_pages|delete|none' => false,

        'site_admin|resource_templates|create|none' => false,
        'site_admin|resource_templates|update|none' => false,
        'site_admin|resource_templates|delete|none' => false,
        'site_admin|assets|create|none' => false,
        'site_admin|assets|update|none' => false,
        'site_admin|assets|delete|none' => false,
        'site_admin|sites|create|none' => false,
        'site_admin|sites|update|none' => false,
        'site_admin|sites|delete|none' => false,
        'site_admin|site_pages|create|none' => false,
        'site_admin|site_pages|update|none' => false,
        'site_admin|site_pages|delete|none' => false,

        'author|resource_templates|create|none' => false,
        'author|resource_templates|update|none' => false,
        'author|resource_templates|delete|none' => false,
        'author|assets|create|none' => false,
        'author|assets|update|none' => false,
        'author|assets|delete|none' => false,
        'author|sites|create|none' => true,
        'author|sites|update|none' => false,
        'author|sites|delete|none' => false,
        'author|site_pages|create|none' => true,
        'author|site_pages|update|none' => false,
        'author|site_pages|delete|none' => false,

        'reviewer|resource_templates|create|none' => false,
        'reviewer|resource_templates|update|none' => false,
        'reviewer|resource_templates|delete|none' => false,
        'reviewer|assets|create|none' => false,
        'reviewer|assets|update|none' => false,
        'reviewer|assets|delete|none' => false,
        'reviewer|sites|create|none' => true,
        'reviewer|sites|update|none' => false,
        'reviewer|sites|delete|none' => false,
        'reviewer|site_pages|create|none' => true,
        'reviewer|site_pages|update|none' => false,
        'reviewer|site_pages|delete|none' => false,

        'researcher|resource_templates|create|none' => false,
        'researcher|resource_templates|update|none' => false,
        'researcher|resource_templates|delete|none' => false,
        'researcher|assets|create|none' => false,
        'researcher|assets|update|none' => false,
        'researcher|assets|delete|none' => false,
        'researcher|sites|create|none' => true,
        'researcher|sites|update|none' => false,
        'researcher|sites|delete|none' => false,
        'researcher|site_pages|create|none' => true,
        'researcher|site_pages|update|none' => false,
        'researcher|site_pages|delete|none' => false,
    ];

    /**
     * Verdicts against a resource of another team, keyed
     * "core role|resource|privilege", for a current member of a different
     * team holding every team flag. Update and delete fail the team
     * membership test; creating ignores which team the resource will land in
     * and passes wherever a core grant survives Teams' rule failing.
     */
    private const EXPECTED_OTHER_TEAM = [
        'editor|resource_templates|create' => true,
        'editor|resource_templates|update' => false,
        'editor|resource_templates|delete' => false,
        'editor|assets|create' => true,
        'editor|assets|update' => false,
        'editor|assets|delete' => false,
        'editor|sites|create' => true,
        'editor|sites|update' => false,
        'editor|sites|delete' => false,
        'editor|site_pages|create' => true,
        'editor|site_pages|update' => false,
        'editor|site_pages|delete' => false,

        'site_admin|resource_templates|create' => true,
        'site_admin|resource_templates|update' => false,
        'site_admin|resource_templates|delete' => false,
        'site_admin|assets|create' => true,
        'site_admin|assets|update' => false,
        'site_admin|assets|delete' => false,
        'site_admin|sites|create' => true,
        'site_admin|sites|update' => false,
        'site_admin|sites|delete' => false,
        'site_admin|site_pages|create' => true,
        'site_admin|site_pages|update' => false,
        'site_admin|site_pages|delete' => false,

        'author|resource_templates|create' => true,
        'author|resource_templates|update' => false,
        'author|resource_templates|delete' => false,
        'author|assets|create' => true,
        'author|assets|update' => false,
        'author|assets|delete' => false,
        'author|sites|create' => true,
        'author|sites|update' => false,
        'author|sites|delete' => false,
        'author|site_pages|create' => true,
        'author|site_pages|update' => false,
        'author|site_pages|delete' => false,

        'reviewer|resource_templates|create' => true,
        'reviewer|resource_templates|update' => false,
        'reviewer|resource_templates|delete' => false,
        'reviewer|assets|create' => true,
        'reviewer|assets|update' => false,
        'reviewer|assets|delete' => false,
        'reviewer|sites|create' => true,
        'reviewer|sites|update' => false,
        'reviewer|sites|delete' => false,
        'reviewer|site_pages|create' => true,
        'reviewer|site_pages|update' => false,
        'reviewer|site_pages|delete' => false,

        'researcher|resource_templates|create' => false,
        'researcher|resource_templates|update' => false,
        'researcher|resource_templates|delete' => false,
        'researcher|assets|create' => false,
        'researcher|assets|update' => false,
        'researcher|assets|delete' => false,
        'researcher|sites|create' => true,
        'researcher|sites|update' => false,
        'researcher|sites|delete' => false,
        'researcher|site_pages|create' => true,
        'researcher|site_pages|update' => false,
        'researcher|site_pages|delete' => false,
    ];

    /**
     * Verdicts with no current team, keyed "core role|resource|privilege".
     *
     * With no current team the Teams assertion denies; roles without core's
     * site-adapter catch-all cannot even create at the adapter level, while
     * site/site-page creates still fall through to core's unasserted
     * adapter grant for non-site_admin roles.
     */
    private const EXPECTED_NO_TEAM = [
        'editor|resource_templates|create' => false,
        'editor|resource_templates|update' => false,
        'editor|resource_templates|delete' => false,
        'editor|assets|create' => false,
        'editor|assets|update' => false,
        'editor|assets|delete' => false,
        'editor|sites|create' => true,
        'editor|sites|update' => false,
        'editor|sites|delete' => false,
        'editor|site_pages|create' => true,
        'editor|site_pages|update' => false,
        'editor|site_pages|delete' => false,

        'site_admin|resource_templates|create' => false,
        'site_admin|resource_templates|update' => false,
        'site_admin|resource_templates|delete' => false,
        'site_admin|assets|create' => false,
        'site_admin|assets|update' => false,
        'site_admin|assets|delete' => false,
        'site_admin|sites|create' => false,
        'site_admin|sites|update' => false,
        'site_admin|sites|delete' => false,
        'site_admin|site_pages|create' => false,
        'site_admin|site_pages|update' => false,
        'site_admin|site_pages|delete' => false,

        'author|resource_templates|create' => false,
        'author|resource_templates|update' => false,
        'author|resource_templates|delete' => false,
        'author|assets|create' => false,
        'author|assets|update' => false,
        'author|assets|delete' => false,
        'author|sites|create' => true,
        'author|sites|update' => false,
        'author|sites|delete' => false,
        'author|site_pages|create' => true,
        'author|site_pages|update' => false,
        'author|site_pages|delete' => false,

        'reviewer|resource_templates|create' => false,
        'reviewer|resource_templates|update' => false,
        'reviewer|resource_templates|delete' => false,
        'reviewer|assets|create' => false,
        'reviewer|assets|update' => false,
        'reviewer|assets|delete' => false,
        'reviewer|sites|create' => true,
        'reviewer|sites|update' => false,
        'reviewer|sites|delete' => false,
        'reviewer|site_pages|create' => true,
        'reviewer|site_pages|update' => false,
        'reviewer|site_pages|delete' => false,

        'researcher|resource_templates|create' => false,
        'researcher|resource_templates|update' => false,
        'researcher|resource_templates|delete' => false,
        'researcher|assets|create' => false,
        'researcher|assets|update' => false,
        'researcher|assets|delete' => false,
        'researcher|sites|create' => true,
        'researcher|sites|update' => false,
        'researcher|sites|delete' => false,
        'researcher|site_pages|create' => true,
        'researcher|site_pages|update' => false,
        'researcher|site_pages|delete' => false,
    ];

    private TeamRepresentation $teamA;

    private TeamRepresentation $teamB;

    private TeamRoleRepresentation $allRole;

    private TeamRoleRepresentation $noneRole;

    /**
     * Ids of the shared team A fixtures, keyed by API resource name.
     *
     * @var array<string, int>
     */
    private array $resourceIds = [];

    /**
     * Users keyed by "core role|team role flags|team", memoised per test.
     *
     * @var array<string, \Omeka\Entity\User>
     */
    private array $userCache = [];

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public function grantingCombos(): array
    {
        return $this->combosMatching(fn (string $key, bool $expected)
            => strpos($key, 'researcher') !== 0 && $expected);
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public function withholdingCombos(): array
    {
        return $this->combosMatching(fn (string $key, bool $expected)
            => strpos($key, 'researcher') !== 0 && !$expected);
    }

    /**
     * @return array<string, array{string}>
     */
    public function coreRoles(): array
    {
        return array_combine(
            self::CORE_ROLES,
            array_map(fn (string $role) => [$role], self::CORE_ROLES)
        );
    }

    /**
     * @param callable $filter Takes "role|resource|privilege|flag", bool $expected.
     * @return array<string, array{string, string, string, string}>
     */
    private function combosMatching(callable $filter): array
    {
        $rows = [];
        foreach (self::EXPECTED_IN_TEAM as $key => $expected) {
            if (!$filter($key, $expected)) {
                continue;
            }
            [$role, $resource, $privilege, $flag] = explode('|', $key);
            $rows[$key] = [$role, $resource, $privilege, $flag];
        }
        return $rows;
    }

    /**
     * @dataProvider grantingCombos
     */
    public function testCurrentTeamMemberWhoseTeamRoleGrantsTheActionCanPerformIt(
        string $coreRole,
        string $resource,
        string $privilege,
        string $flag
    ): void {
        $this->currentTeamMember($coreRole, $flag, 'A');

        $this->assertTrue($this->teamAclAllowed($resource, $privilege));
    }

    /**
     * @dataProvider withholdingCombos
     */
    public function testCurrentTeamMemberWhoseTeamRoleWithholdsTheActionCannotPerformIt(
        string $coreRole,
        string $resource,
        string $privilege,
        string $flag
    ): void {
        $this->currentTeamMember($coreRole, $flag, 'A');

        $this->assertFalse($this->teamAclAllowed($resource, $privilege));
    }

    /**
     * Teams registers no researcher rule; the captured rows are core's own
     * verdicts, which the mirrored site_permission (admin, for a role with
     * can_administer_sites) makes pass for site/site-page update and site-page
     * delete, but never for deleting the site itself.
     */
    public function testResearcherCurrentTeamMemberWithEveryFlagKeepsOnlyCoreSiteVerdicts(): void
    {
        $this->currentTeamMember('researcher', 'all', 'A');

        $this->assertSame(
            $this->expectedInTeamSlice('researcher', 'all'),
            $this->allVerdicts()
        );
    }

    /**
     * A researcher in a team whose role has no flags keeps core's mirrored
     * viewer permission, which grants none of these actions.
     */
    public function testResearcherCurrentTeamMemberWithoutFlagsCannotManageSites(): void
    {
        $this->currentTeamMember('researcher', 'none', 'A');

        $this->assertSame(
            $this->expectedInTeamSlice('researcher', 'none'),
            $this->allVerdicts()
        );
    }

    /**
     * A user whose current team is not the resource's team cannot manage it;
     * adapter-level creates pass where core's grant survives.
     *
     * @dataProvider coreRoles
     */
    public function testCurrentMemberOfAnotherTeamCannotManageItsResources(string $coreRole): void
    {
        $this->currentTeamMember($coreRole, 'all', 'B');

        $this->assertSame(
            $this->expectedSlice(self::EXPECTED_OTHER_TEAM, $coreRole),
            $this->allVerdicts()
        );
    }

    /**
     * Without a current team nothing Teams polices passes, except the
     * site/site-page adapter create check core leaves open.
     *
     * @dataProvider coreRoles
     */
    public function testUserWithoutCurrentTeamCannotManageResources(string $coreRole): void
    {
        $this->loginAsAdmin();
        $this->resourceIds();
        $this->login($this->createUser($coreRole));

        $this->assertSame(
            $this->expectedSlice(self::EXPECTED_NO_TEAM, $coreRole),
            $this->allVerdicts()
        );
    }

    public function testMakeSiteSettingTakesEffectOnlyWhenTheAclIsRebuiltAfterSavingIt(): void
    {
        $this->loginAsTeamManager('site_admin');
        $acl = $this->getServiceLocator()->get('Omeka\Acl');
        // The setting was never saved, so boot denied site_admin site creates.
        $this->assertFalse($acl->userIsAllowed(Site::class, 'create'));

        // Saving the setting does not change the ACL built for this run.
        $this->getServiceLocator()->get('Omeka\Settings')->set('teams_site_admin_make_site', '1');
        $this->assertFalse($acl->userIsAllowed(Site::class, 'create'));

        // The rebuild path: build a fresh core ACL and re-apply Teams' rules,
        // as the module config form's rebuild button does.
        $this->assertTrue(
            $this->aclWithSettings([])->userIsAllowed(Site::class, 'create')
        );
    }

    public function testEditorCanCreateSitesWhenEditorMakeSiteSettingIsOn(): void
    {
        $this->loginAsTeamManager('editor');
        $acl = $this->aclWithSettings(['teams_editor_make_site' => '1']);

        $this->assertTrue($acl->userIsAllowed(Site::class, 'create'));
    }

    public function testTeamRoleWithoutCanAddSitePagesCannotCreateSitesEvenWhenMakeSiteSettingsAreOn(): void
    {
        foreach (['site_admin', 'editor'] as $coreRole) {
            $this->loginAsTeamManager($coreRole, 'none');
            $acl = $this->aclWithSettings([
                'teams_site_admin_make_site' => '1',
                'teams_editor_make_site' => '1',
            ]);
            $this->assertFalse(
                $acl->userIsAllowed(Site::class, 'create'),
                $coreRole . ' with a flagless team role'
            );
        }
    }

    public function testTogglingMakeUserSettingChangesSiteAdminUserCreateOnlyOnAclRebuild(): void
    {
        // A fresh install saved '1', so the ACL built at boot allows.
        $this->loginAsTeamManager('site_admin');
        $acl = $this->getServiceLocator()->get('Omeka\Acl');
        $this->assertTrue($acl->userIsAllowed(User::class, 'create'));

        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $settings->set('teams_site_admin_make_user', '0');
        // Enforced only once the ACL is rebuilt from the new setting.
        $this->assertTrue($acl->userIsAllowed(User::class, 'create'));
        $this->assertFalse(
            $this->aclWithSettings([])->userIsAllowed(User::class, 'create')
        );

        $settings->set('teams_site_admin_make_user', '1');
        $this->assertTrue(
            $this->aclWithSettings([])->userIsAllowed(User::class, 'create')
        );
    }

    /**
     * Known bug: when the team-user adapter's own teamAuthority denies a
     * non-global-admin's create, the denial message reads the request's
     * 'o:team' key, which the legacy 'team' payload does not carry, so
     * building the message raises "Undefined array key "o:team"" instead of
     * a PermissionDeniedException.
     *
     * The join adapters are registered with the ACL assertion, so a create
     * the team table denies for the caller's current team is denied at the
     * manager level before the adapter runs. The adapter-level denial (and
     * this message bug) is reached when the caller's current team allows
     * the create but the target team is one the caller has no membership
     * in.
     */
    public function testKnownBugTeamUserCreateDenialMessageUsesMissingOTeamKey(): void
    {
        $homeTeam = $this->createTeam('known-bug-acl2-home');
        $team = $this->createTeam('known-bug-acl2');
        $role = $this->createTeamRole(TeamRolePermissions::NONE, 'known-bug-acl2-role');
        $homeRole = $this->createTeamRole(
            ['can_administer_team' => 1],
            'known-bug-acl2-home-role'
        );
        $outsider = $this->createUser('editor');
        $victim = $this->createUser('author');
        $this->addUserToTeam($outsider, $homeTeam, $homeRole, true);
        $this->login($outsider);

        try {
            $this->api()->create('team-user', [
                'team' => $team->id(),
                'user' => $victim->getId(),
                'role' => $role->id(),
            ]);
            $this->fail('Expected the team authority to deny this create.');
        } catch (Warning $e) {
            $this->assertStringContainsString('o:team', $e->getMessage());
        }
    }

    /**
     * @param array<string, bool> $expected
     * @param string $coreRole
     * @return array<string, bool>
     */
    private function expectedSlice(array $expected, string $coreRole): array
    {
        $slice = [];
        foreach (self::RESOURCES as $resource => $_) {
            foreach (self::PRIVILEGES as $privilege) {
                $slice["$resource|$privilege"] = $expected["$coreRole|$resource|$privilege"];
            }
        }
        return $slice;
    }

    /**
     * @param string $coreRole
     * @param string $flag 'all' or 'none'
     * @return array<string, bool>
     */
    private function expectedInTeamSlice(string $coreRole, string $flag): array
    {
        $slice = [];
        foreach (self::RESOURCES as $resource => $_) {
            foreach (self::PRIVILEGES as $privilege) {
                $slice["$resource|$privilege"] =
                    self::EXPECTED_IN_TEAM["$coreRole|$resource|$privilege|$flag"];
            }
        }
        return $slice;
    }

    /**
     * @return array<string, bool>
     */
    private function allVerdicts(): array
    {
        $actual = [];
        foreach (self::RESOURCES as $resource => $_) {
            foreach (self::PRIVILEGES as $privilege) {
                $actual["$resource|$privilege"] = $this->teamAclAllowed($resource, $privilege);
            }
        }
        return $actual;
    }

    /**
     * Runs the ACL check the API performs for the given privilege against
     * the shared team A resource.
     *
     * @param string $resource API resource name
     * @param string $privilege
     * @return bool
     */
    private function teamAclAllowed(string $resource, string $privilege): bool
    {
        [$adapterClass, $entityClass] = self::RESOURCES[$resource];
        $acl = $this->getServiceLocator()->get('Omeka\Acl');
        if ($privilege === 'create') {
            return $acl->userIsAllowed($adapterClass, 'create');
        }
        $entity = $this->entityManager()->find($entityClass, $this->resourceIds()[$resource]);
        return $acl->userIsAllowed($entity, $privilege);
    }

    /**
     * Builds (once) teams, roles and one resource of each kind in team A.
     *
     * @return array<string, int>
     */
    private function resourceIds(): array
    {
        if ($this->resourceIds) {
            return $this->resourceIds;
        }
        $this->teamA = $this->createTeam('acl2-a');
        $this->teamB = $this->createTeam('acl2-b');
        $this->allRole = $this->createTeamRole(TeamRolePermissions::ALL, 'acl2-all');
        $this->noneRole = $this->createTeamRole(TeamRolePermissions::NONE, 'acl2-none');

        $template = $this->api()->create('resource_templates', [
            'o:label' => $this->uniqueName('template'),
            'o-module-teams:Team' => [$this->teamA->id()],
        ])->getContent();

        $asset = $this->createAsset();
        $this->addAssetToTeams($asset->getId(), [$this->teamA->id()]);

        $site = $this->createSite([$this->teamA->id()]);
        $page = $this->api()->create('site_pages', [
            'o:title' => $this->uniqueName('page'),
            'o:slug' => $this->uniqueName('page'),
            'o:site' => ['o:id' => $site->id()],
            'o:is_public' => false,
            'o:text' => ['o:status' => 0, 'o:data' => '<p>acl2</p>'],
        ])->getContent();

        return $this->resourceIds = [
            'resource_templates' => $template->id(),
            'assets' => $asset->getId(),
            'sites' => $site->id(),
            'site_pages' => $page->id(),
        ];
    }

    /**
     * Logs in a user with the given core role whose current team is team A
     * or team B, holding the "all" or "none" team role.
     *
     * @param string $coreRole
     * @param string $flag 'all' or 'none'
     * @param string $team 'A' or 'B'
     * @return \Omeka\Entity\User
     */
    private function currentTeamMember(string $coreRole, string $flag, string $team)
    {
        $key = "$coreRole|$flag|$team";
        if (isset($this->userCache[$key])) {
            $this->login($this->userCache[$key]);
            return $this->userCache[$key];
        }
        $this->loginAsAdmin();
        $this->resourceIds();
        $user = $this->createUser($coreRole);
        $this->addUserToTeam(
            $user,
            $team === 'A' ? $this->teamA : $this->teamB,
            $flag === 'all' ? $this->allRole : $this->noneRole,
            true
        );
        $this->userCache[$key] = $user;
        $this->login($user);
        return $user;
    }

    /**
     * Logs in a new user with the given core role who is a current member of
     * a fresh team holding every (or no) Teams permission.
     *
     * @param string $coreRole
     * @param string $flag 'all' or 'none'
     */
    private function loginAsTeamManager(string $coreRole, string $flag = 'all'): void
    {
        $this->loginAsAdmin();
        $user = $this->createUser($coreRole);
        $this->addUserToTeam(
            $user,
            $this->createTeam($this->uniqueName('acl2')),
            $flag === 'all'
                ? $this->createTeamRole(TeamRolePermissions::ALL, $this->uniqueName('acl2'))
                : $this->createTeamRole(TeamRolePermissions::NONE, $this->uniqueName('acl2')),
            true
        );
        $this->login($user);
        $this->clearEntityManager();
    }

    /**
     * Returns a fresh ACL with core and Teams rules, built with the given
     * Teams settings, applied the way Module::addAclRules() does at boot.
     *
     * @param array $settings Teams global settings to set first.
     * @return Acl
     */
    private function aclWithSettings(array $settings): Acl
    {
        $services = $this->getServiceLocator();
        $this->assertInstanceOf(ServiceManager::class, $services);
        foreach ($settings as $name => $value) {
            $services->get('Omeka\Settings')->set($name, $value);
        }
        $acl = (new AclFactory())($services, 'Omeka\Acl');
        $services->setAllowOverride(true);
        $previous = $services->get('Omeka\Acl');
        $services->setService('Omeka\Acl', $acl);
        try {
            $module = $services->get('ModuleManager')->getModule('Teams');
            $addAclRules = new \ReflectionMethod(Module::class, 'addAclRules');
            $addAclRules->setAccessible(true);
            $addAclRules->invoke($module);
        } finally {
            $services->setService('Omeka\Acl', $previous);
            $services->setAllowOverride(false);
        }
        return $acl;
    }
}
