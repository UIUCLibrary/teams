<?php
namespace TeamsTest\Db;

use Omeka\Entity\Item;
use Omeka\Entity\ItemSet;
use Omeka\Entity\Media;
use Teams\Api\Representation\TeamRepresentation;
use Teams\Api\Representation\TeamRoleRepresentation;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Pins the ACL verdicts Teams registers for core roles over item-like
 * resources.
 *
 * For each combination of core role, resource (Item, ItemSet, Media),
 * privilege (create, update, delete) and team role (every flag set, no flag
 * set), the expected verdicts are encoded as constants captured from the
 * current code. Each verdict is the check the API layer performs on Teams'
 * rules: "create" is checked against the API adapter resource (as
 * Omeka\Api\Manager::execute() checks the adapter it serves) and
 * "update"/"delete" against the entity itself (as AbstractEntityAdapter
 * does). A failure here means the matrix changed, not that the harness is
 * wrong.
 *
 * Deliberately outside this matrix: for update and delete requests the API
 * must also pass an adapter-level check whose rules Teams does not register,
 * so core rules alone decide it.
 */
class AclResourceMatrixTest extends DbTestCase
{
    private const CORE_ROLES = ['editor', 'site_admin', 'author', 'reviewer', 'researcher'];

    /**
     * API resource name => [ACL resource id of the API adapter, entity class].
     */
    private const RESOURCES = [
        'items' => ['Omeka\Api\Adapter\ItemAdapter', Item::class],
        'item_sets' => ['Omeka\Api\Adapter\ItemSetAdapter', ItemSet::class],
        'media' => ['Omeka\Api\Adapter\MediaAdapter', Media::class],
    ];

    private const PRIVILEGES = ['create', 'update', 'delete'];

    /**
     * Verdicts for a current member of the resource's team, keyed
     * "core role|resource|privilege|team role flags".
     *
     * A non-researcher member is allowed exactly when their team role sets
     * the matching flag (can_add_items gates create for all three resources;
     * can_add_itemsets plays no part in these checks). For author and
     * reviewer this replaces core's narrower entity-level rules (author's
     * OwnsEntityAssertion), so team membership, not ownership, decides the
     * Teams-level verdict. Teams registers no rule for researcher, leaving
     * core's read-only role in place.
     */
    private const EXPECTED_IN_TEAM = [
        'editor|items|create|all' => true,
        'editor|items|create|none' => false,
        'editor|items|update|all' => true,
        'editor|items|update|none' => false,
        'editor|items|delete|all' => true,
        'editor|items|delete|none' => false,
        'editor|item_sets|create|all' => true,
        'editor|item_sets|create|none' => false,
        'editor|item_sets|update|all' => true,
        'editor|item_sets|update|none' => false,
        'editor|item_sets|delete|all' => true,
        'editor|item_sets|delete|none' => false,
        'editor|media|create|all' => true,
        'editor|media|create|none' => false,
        'editor|media|update|all' => true,
        'editor|media|update|none' => false,
        'editor|media|delete|all' => true,
        'editor|media|delete|none' => false,

        'site_admin|items|create|all' => true,
        'site_admin|items|create|none' => false,
        'site_admin|items|update|all' => true,
        'site_admin|items|update|none' => false,
        'site_admin|items|delete|all' => true,
        'site_admin|items|delete|none' => false,
        'site_admin|item_sets|create|all' => true,
        'site_admin|item_sets|create|none' => false,
        'site_admin|item_sets|update|all' => true,
        'site_admin|item_sets|update|none' => false,
        'site_admin|item_sets|delete|all' => true,
        'site_admin|item_sets|delete|none' => false,
        'site_admin|media|create|all' => true,
        'site_admin|media|create|none' => false,
        'site_admin|media|update|all' => true,
        'site_admin|media|update|none' => false,
        'site_admin|media|delete|all' => true,
        'site_admin|media|delete|none' => false,

        'author|items|create|all' => true,
        'author|items|create|none' => false,
        'author|items|update|all' => true,
        'author|items|update|none' => false,
        'author|items|delete|all' => true,
        'author|items|delete|none' => false,
        'author|item_sets|create|all' => true,
        'author|item_sets|create|none' => false,
        'author|item_sets|update|all' => true,
        'author|item_sets|update|none' => false,
        'author|item_sets|delete|all' => true,
        'author|item_sets|delete|none' => false,
        'author|media|create|all' => true,
        'author|media|create|none' => false,
        'author|media|update|all' => true,
        'author|media|update|none' => false,
        'author|media|delete|all' => true,
        'author|media|delete|none' => false,

        'reviewer|items|create|all' => true,
        'reviewer|items|create|none' => false,
        'reviewer|items|update|all' => true,
        'reviewer|items|update|none' => false,
        'reviewer|items|delete|all' => true,
        'reviewer|items|delete|none' => false,
        'reviewer|item_sets|create|all' => true,
        'reviewer|item_sets|create|none' => false,
        'reviewer|item_sets|update|all' => true,
        'reviewer|item_sets|update|none' => false,
        'reviewer|item_sets|delete|all' => true,
        'reviewer|item_sets|delete|none' => false,
        'reviewer|media|create|all' => true,
        'reviewer|media|create|none' => false,
        'reviewer|media|update|all' => true,
        'reviewer|media|update|none' => false,
        'reviewer|media|delete|all' => true,
        'reviewer|media|delete|none' => false,

        'researcher|items|create|all' => false,
        'researcher|items|create|none' => false,
        'researcher|items|update|all' => false,
        'researcher|items|update|none' => false,
        'researcher|items|delete|all' => false,
        'researcher|items|delete|none' => false,
        'researcher|item_sets|create|all' => false,
        'researcher|item_sets|create|none' => false,
        'researcher|item_sets|update|all' => false,
        'researcher|item_sets|update|none' => false,
        'researcher|item_sets|delete|all' => false,
        'researcher|item_sets|delete|none' => false,
        'researcher|media|create|all' => false,
        'researcher|media|create|none' => false,
        'researcher|media|update|all' => false,
        'researcher|media|update|none' => false,
        'researcher|media|delete|all' => false,
        'researcher|media|delete|none' => false,
    ];

    /**
     * Verdicts against a resource of another team, keyed
     * "core role|resource|privilege", for a current member of a different
     * team holding every team flag. Update and delete fail the team
     * membership test; create ignores which team the resource will land in
     * and is still allowed for roles whose core grants are gated.
     */
    private const EXPECTED_OTHER_TEAM = [
        'editor|items|create' => true,
        'editor|items|update' => false,
        'editor|items|delete' => false,
        'editor|item_sets|create' => true,
        'editor|item_sets|update' => false,
        'editor|item_sets|delete' => false,
        'editor|media|create' => true,
        'editor|media|update' => false,
        'editor|media|delete' => false,

        'site_admin|items|create' => true,
        'site_admin|items|update' => false,
        'site_admin|items|delete' => false,
        'site_admin|item_sets|create' => true,
        'site_admin|item_sets|update' => false,
        'site_admin|item_sets|delete' => false,
        'site_admin|media|create' => true,
        'site_admin|media|update' => false,
        'site_admin|media|delete' => false,

        'author|items|create' => true,
        'author|items|update' => false,
        'author|items|delete' => false,
        'author|item_sets|create' => true,
        'author|item_sets|update' => false,
        'author|item_sets|delete' => false,
        'author|media|create' => true,
        'author|media|update' => false,
        'author|media|delete' => false,

        'reviewer|items|create' => true,
        'reviewer|items|update' => false,
        'reviewer|items|delete' => false,
        'reviewer|item_sets|create' => true,
        'reviewer|item_sets|update' => false,
        'reviewer|item_sets|delete' => false,
        'reviewer|media|create' => true,
        'reviewer|media|update' => false,
        'reviewer|media|delete' => false,

        'researcher|items|create' => false,
        'researcher|items|update' => false,
        'researcher|items|delete' => false,
        'researcher|item_sets|create' => false,
        'researcher|item_sets|update' => false,
        'researcher|item_sets|delete' => false,
        'researcher|media|create' => false,
        'researcher|media|update' => false,
        'researcher|media|delete' => false,
    ];

    /**
     * Verdicts with no current team, keyed "core role|resource|privilege".
     *
     * With no current team the Teams assertion denies, and because Teams
     * replaced core\'s own allow for these resource/privilege pairs even
     * creating is denied, even for a core editor.
     */
    private const EXPECTED_NO_TEAM = [
        'editor|items|create' => false,
        'editor|items|update' => false,
        'editor|items|delete' => false,
        'editor|item_sets|create' => false,
        'editor|item_sets|update' => false,
        'editor|item_sets|delete' => false,
        'editor|media|create' => false,
        'editor|media|update' => false,
        'editor|media|delete' => false,

        'site_admin|items|create' => false,
        'site_admin|items|update' => false,
        'site_admin|items|delete' => false,
        'site_admin|item_sets|create' => false,
        'site_admin|item_sets|update' => false,
        'site_admin|item_sets|delete' => false,
        'site_admin|media|create' => false,
        'site_admin|media|update' => false,
        'site_admin|media|delete' => false,

        'author|items|create' => false,
        'author|items|update' => false,
        'author|items|delete' => false,
        'author|item_sets|create' => false,
        'author|item_sets|update' => false,
        'author|item_sets|delete' => false,
        'author|media|create' => false,
        'author|media|update' => false,
        'author|media|delete' => false,

        'reviewer|items|create' => false,
        'reviewer|items|update' => false,
        'reviewer|items|delete' => false,
        'reviewer|item_sets|create' => false,
        'reviewer|item_sets|update' => false,
        'reviewer|item_sets|delete' => false,
        'reviewer|media|create' => false,
        'reviewer|media|update' => false,
        'reviewer|media|delete' => false,

        'researcher|items|create' => false,
        'researcher|items|update' => false,
        'researcher|items|delete' => false,
        'researcher|item_sets|create' => false,
        'researcher|item_sets|update' => false,
        'researcher|item_sets|delete' => false,
        'researcher|media|create' => false,
        'researcher|media|update' => false,
        'researcher|media|delete' => false,
    ];

    private TeamRepresentation $teamA;

    private TeamRepresentation $teamB;

    private TeamRoleRepresentation $allRole;

    private TeamRoleRepresentation $noneRole;

    /**
     * Ids of the shared fixtures in team A, keyed by API resource name.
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
     * @return array<string, array{string, string, string}>
     */
    public function researcherCombos(): array
    {
        return array_map(
            fn (array $row) => array_slice($row, 1),
            $this->combosMatching(fn (string $key, bool $expected)
                => strpos($key, 'researcher') === 0)
        );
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
     * @dataProvider researcherCombos
     */
    public function testResearcherWhoManagesTeamIsNeverGrantedTeamResourceActions(
        string $resource,
        string $privilege,
        string $flag
    ): void {
        $this->currentTeamMember('researcher', $flag, 'A');

        $this->assertFalse($this->teamAclAllowed($resource, $privilege));
    }

    /**
     * A user whose current team is not the resource's team cannot update or
     * delete it; creating still passes, as it checks only team role flags.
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
     * Without a current team nothing passes the Teams assertion, not even
     * creating for a core role that may otherwise create.
     *
     * @dataProvider coreRoles
     */
    public function testUserWithoutCurrentTeamCannotManageAnyResource(string $coreRole): void
    {
        $this->loginAsAdmin();
        $this->resourceIds();
        $this->login($this->createUser($coreRole));

        $this->assertSame(
            $this->expectedSlice(self::EXPECTED_NO_TEAM, $coreRole),
            $this->allVerdicts()
        );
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
     * Runs the ACL check the API performs for the given privilege.
     *
     * "create" is checked against the API adapter class (the resource id of
     * the adapter Omeka\Api\Manager authorizes against); "update" and
     * "delete" against the entity itself, as AbstractEntityAdapter does.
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
        $this->teamA = $this->createTeam('acl-matrix-a');
        $this->teamB = $this->createTeam('acl-matrix-b');
        $this->allRole = $this->createTeamRole(TeamRolePermissions::ALL, 'acl-matrix-all');
        $this->noneRole = $this->createTeamRole(TeamRolePermissions::NONE, 'acl-matrix-none');

        $item = $this->api()->create('items', [])->getContent();
        $itemSet = $this->api()->create('item_sets', ['add_team' => [$this->teamA->id()]])->getContent();
        $itemWithMedia = $this->api()->create('items', [
            'o:media' => [['o:ingester' => 'html', 'html' => '<p>' . $this->uniqueName('media') . '</p>']],
        ])->getContent();
        $media = $itemWithMedia->media()[0];

        $this->addResourceToTeams($item->id(), [$this->teamA->id()]);
        $this->addResourceToTeams($media->id(), [$this->teamA->id()]);

        return $this->resourceIds = [
            'items' => $item->id(),
            'item_sets' => $itemSet->id(),
            'media' => $media->id(),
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
}
