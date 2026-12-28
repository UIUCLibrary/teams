<?php
namespace Teams\Acl;

use Laminas\Permissions\Acl\Acl;
use Laminas\Permissions\Acl\Assertion\AssertionInterface;
use Laminas\Permissions\Acl\Resource\ResourceInterface;
use Laminas\Permissions\Acl\Resource\GenericResource;
use Laminas\Permissions\Acl\Role\RoleInterface;
use Laminas\Authentication\AuthenticationService;
use Doctrine\ORM\EntityManager;
use Omeka\Entity\EntityInterface;
use Omeka\Entity\User;
use Teams\Entity\TeamUser;
use Teams\Service\TeamPermissionChecker;

/**
 * ACL bridge between the Laminas ACL and TeamPermissionChecker.
 *
 * AclRuleManager registers this assertion only for the domains it polices:
 * the resource domain (ITEM, ITEM_SET, MEDIA, ASSET, RESOURCE_TEMPLATE
 * entities and their adapters, the Teams team resource entities, and the
 * team-resource and team-resource-template join adapters), the site domain
 * (SITE, SITE_PAGE entities and their adapters, and the team-site join
 * adapter), and the team_user domain (the team-user join adapter). For
 * those classes it maps the requested privilege onto
 * TeamPermissionChecker::isAllowed(); the checker's rule table is the only
 * policy the assertion applies. The Teams entity classes outside the three
 * domains (Team, TeamRole) are never registered with this assertion —
 * TeamRole is allowed to global admins directly in AclRuleManager — so they
 * are not policed here.
 *
 * Adapter-level checks (core and join adapters) are answered from the
 * checker with the user's current team and no in-team resource test: the
 * adapters' own teamAuthority() validates the specific team id from the
 * request. Entity classes keep the full flow, including the current
 * membership and the resource-in-team test.
 *
 * Read and search of a resource in the user's current team are always
 * allowed (visibility is a workspace scope, not a permission).
 *
 * The current team of a user is the membership with the greatest
 * current_rank, ties broken by the lowest id (first joined); there is no
 * flag that can be left unset. A user without any membership is denied
 * everything.
 *
 * The assertion is used with AssertionNegation in ACL deny rules, creating
 * a pattern where access is denied unless the assertion grants permission
 * (double-negative pattern).
 */
class TeamRolePermissionAssertion implements AssertionInterface
{
    /**
     * Item-like entities (Item, ItemSet, Media) that map to TeamResource repository
     */
    private const ITEM_ENTITIES = [
        \Omeka\Entity\Item::class,
        \Omeka\Entity\ItemSet::class,
        \Omeka\Entity\Media::class,
    ];

    /**
     * Resource entity classes controlled by resource permissions.
     * Includes Items, ItemSets, Media, Assets, ResourceTemplates, and team resource entities.
     * Used by Module.php for configuring entity-level ACL rules.
     */
    public const RESOURCE_ENTITIES_FOR_ACL = [
        \Omeka\Entity\Item::class,
        \Omeka\Entity\ItemSet::class,
        \Omeka\Entity\Media::class,
        \Omeka\Entity\Asset::class,
        \Omeka\Entity\ResourceTemplate::class,
        \Teams\Entity\TeamResource::class,
        \Teams\Entity\TeamAsset::class,
    ];

    /**
     * Resource API adapter classes controlled by resource permissions.
     * Used by Module.php for configuring adapter-level ACL rules.
     */
    public const RESOURCE_ADAPTERS_FOR_ACL = [
        \Omeka\Api\Adapter\ItemAdapter::class,
        \Omeka\Api\Adapter\ItemSetAdapter::class,
        \Omeka\Api\Adapter\MediaAdapter::class,
        \Omeka\Api\Adapter\AssetAdapter::class,
        \Omeka\Api\Adapter\ResourceTemplateAdapter::class,
    ];

    /**
     * Site entity classes controlled by site permissions.
     * Used by Module.php for configuring entity-level ACL rules.
     */
    public const SITE_ENTITIES_FOR_ACL = [
        \Omeka\Entity\Site::class,
        \Omeka\Entity\SitePage::class,
    ];

    /**
     * Site API adapter classes controlled by site permissions.
     * Used by Module.php for configuring adapter-level ACL rules.
     */
    public const SITE_ADAPTERS_FOR_ACL = [
        \Omeka\Api\Adapter\SiteAdapter::class,
        \Omeka\Api\Adapter\SitePageAdapter::class,
    ];

    /**
     * Teams join API adapter classes for the resource domain. Registered
     * with the ACL assertion by AclRuleManager so the team permission table
     * decides who may create, update and delete join rows through the API.
     */
    public const JOIN_RESOURCE_ADAPTERS_FOR_ACL = [
        \Teams\Api\Adapter\TeamResourceAdapter::class,
        \Teams\Api\Adapter\TeamResourceTemplateAdapter::class,
    ];

    /**
     * Teams join API adapter classes for the site domain.
     */
    public const JOIN_SITE_ADAPTERS_FOR_ACL = [
        \Teams\Api\Adapter\TeamSiteAdapter::class,
    ];

    /**
     * Teams join API adapter classes for the team_user domain.
     */
    public const JOIN_TEAM_USER_ADAPTERS_FOR_ACL = [
        \Teams\Api\Adapter\TeamUserAdapter::class,
    ];

    /**
     * Every Teams join API adapter, merged across the three domains.
     */
    public const JOIN_ADAPTERS_FOR_ACL = [
        ...self::JOIN_RESOURCE_ADAPTERS_FOR_ACL,
        ...self::JOIN_SITE_ADAPTERS_FOR_ACL,
        ...self::JOIN_TEAM_USER_ADAPTERS_FOR_ACL,
    ];

    /**
     * Every resource-domain class this assertion polices: the resource
     * entities and adapters merged.
     */
    private const RESOURCE_DOMAINS = [
        \Omeka\Entity\Item::class,
        \Omeka\Entity\ItemSet::class,
        \Omeka\Entity\Media::class,
        \Omeka\Entity\Asset::class,
        \Omeka\Entity\ResourceTemplate::class,
        \Teams\Entity\TeamResource::class,
        \Teams\Entity\TeamAsset::class,
        \Omeka\Api\Adapter\ItemAdapter::class,
        \Omeka\Api\Adapter\ItemSetAdapter::class,
        \Omeka\Api\Adapter\MediaAdapter::class,
        \Omeka\Api\Adapter\AssetAdapter::class,
        \Omeka\Api\Adapter\ResourceTemplateAdapter::class,
        ...self::JOIN_RESOURCE_ADAPTERS_FOR_ACL,
    ];

    /**
     * Every site-domain class this assertion polices: the site entities and
     * adapters merged.
     */
    private const SITE_DOMAINS = [
        \Omeka\Entity\Site::class,
        \Omeka\Entity\SitePage::class,
        \Omeka\Api\Adapter\SiteAdapter::class,
        \Omeka\Api\Adapter\SitePageAdapter::class,
        ...self::JOIN_SITE_ADAPTERS_FOR_ACL,
    ];

    /**
     * Every team_user-domain class this assertion polices: the team-user
     * join adapter.
     */
    private const TEAM_USER_DOMAINS = [
        ...self::JOIN_TEAM_USER_ADAPTERS_FOR_ACL,
    ];

    /**
     * Every adapter class this assertion answers directly from the
     * checker: the core and join adapters merged.
     */
    private const ALL_ADAPTERS_FOR_ACL = [
        ...self::RESOURCE_ADAPTERS_FOR_ACL,
        ...self::SITE_ADAPTERS_FOR_ACL,
        ...self::JOIN_ADAPTERS_FOR_ACL,
    ];

    /**
     * @var AuthenticationService
     */
    protected AuthenticationService $auth;

    /**
     * @var EntityManager
     */
    protected EntityManager $entityManager;

    /**
     * @var TeamPermissionChecker
     */
    protected TeamPermissionChecker $checker;

    /**
     * @param AuthenticationService $auth
     * @param EntityManager $entityManager
     * @param TeamPermissionChecker $checker
     */
    public function __construct(
        AuthenticationService $auth,
        EntityManager $entityManager,
        TeamPermissionChecker $checker
    ) {
        $this->auth = $auth;
        $this->entityManager = $entityManager;
        $this->checker = $checker;
    }

    /**
     * Assert whether the current user may perform the privilege on the
     * resource, per the team permission rule table.
     *
     * Adapter classes (core and join) are answered directly from the
     * checker with the user's current team: the adapter-level check is about
     * the join row the caller is creating or removing, and the adapters'
     * own teamAuthority() validates the specific team id from the request.
     *
     * Entity creates and batch operations never need the resource-in-team
     * test: the resource does not belong to a team yet (create), or the
     * batch privileges only control form controls (batch update and delete,
     * which in practice run as a series of individual operations).
     *
     * @param Acl $acl
     * @param RoleInterface|null $role
     * @param ResourceInterface|null $resource
     * @param string|null $privilege
     * @return bool
     */
    public function assert(
        Acl $acl,
        ?RoleInterface $role = null,
        ?ResourceInterface $resource = null,
        $privilege = null
    ): bool {
        $user = $this->auth->getIdentity();
        if (!$user instanceof User) {
            return false;
        }

        $resourceClass = $this->getResourceClass($resource);
        if (in_array($resourceClass, self::RESOURCE_DOMAINS, true)) {
            $domain = 'resource';
        } elseif (in_array($resourceClass, self::SITE_DOMAINS, true)) {
            $domain = 'site';
        } elseif (in_array($resourceClass, self::TEAM_USER_DOMAINS, true)) {
            $domain = 'team_user';
        } else {
            // A class outside the policed domains (e.g. Job, Property)
            // is not authorized by this assertion.
            return false;
        }

        if (in_array($resourceClass, self::ALL_ADAPTERS_FOR_ACL, true)) {
            return $this->assertAdapter($user, $privilege, $domain);
        }

        if ($privilege === 'create') {
            return $this->checker->isAllowed($user, 'add', $domain);
        }
        if (in_array($privilege, ['batch_delete', 'batch_delete_all'], true)) {
            return $this->checker->isAllowed($user, 'delete', $domain);
        }
        if (in_array($privilege, ['batch_update', 'batch_update_all'], true)) {
            return $this->checker->isAllowed($user, 'update', $domain);
        }

        $teamUser = $this->currentMembership($user);
        if ($teamUser === null || !$this->isResourceInTeam($resource, $teamUser)) {
            return false;
        }

        if ($privilege === 'read' || ($privilege === 'search' && $domain === 'resource')) {
            return true;
        }
        if ($privilege === 'update' || $privilege === 'delete') {
            return $this->checker->isAllowed($user, $privilege, $domain, $teamUser->getTeam()->getId());
        }
        return false;
    }

    /**
     * Answer an adapter-level check from the checker with the user's
     * current team, mapping the requested privilege onto the checker's
     * actions.
     *
     * @param User $user
     * @param string|null $privilege
     * @param string $domain
     * @return bool
     */
    private function assertAdapter(User $user, ?string $privilege, string $domain): bool
    {
        // Read and search of join rows are workspace scope, not a
        // permission: any member may read them (the adapters' buildQuery
        // filters to the current team), and the team-resource delete path
        // searches existing join rows through the API. A user without any
        // membership is still denied everything.
        if ($privilege === 'read' || $privilege === 'search') {
            return $this->currentMembership($user) !== null;
        }
        if ($privilege === 'create') {
            return $this->checker->isAllowed($user, 'add', $domain);
        }
        if (in_array($privilege, ['update', 'batch_update', 'batch_update_all'], true)) {
            return $this->checker->isAllowed($user, 'update', $domain);
        }
        if (in_array($privilege, ['delete', 'batch_delete', 'batch_delete_all'], true)) {
            return $this->checker->isAllowed($user, 'delete', $domain);
        }
        return false;
    }

    /**
     * Returns the user's current team membership: the one with the greatest
     * current_rank, ties broken by the team joined first (lowest team_user
     * id). A user with any membership always has one.
     *
     * @param User $user
     * @return TeamUser|null
     */
    private function currentMembership(User $user): ?TeamUser
    {
        return $this->entityManager->getRepository(TeamUser::class)
            ->findOneBy(['user' => $user->getId()], ['current_rank' => 'DESC', 'id' => 'ASC']);
    }

    /**
     * Check if a resource belongs to the user's current team.
     *
     * Returns false if:
     * - Resource is a GenericResource (only has class identifier, no entity data)
     * - Resource is not an EntityInterface (cannot access entity methods)
     * - Resource is not found in the team's resource associations
     *
     * Requires an entity instance to verify team membership because it needs to access
     * entity-specific methods like getId(), getSite(), and getResource().
     *
     * @param mixed $resource The resource to check (accepts ResourceInterface or entity instances)
     * @param TeamUser $teamUser The user's current team membership record
     * @return bool True if the resource belongs to the user's team, false otherwise
     */
    private function isResourceInTeam(mixed $resource, TeamUser $teamUser): bool
    {
        // Can't verify team membership without an actual entity instance
        if ($resource instanceof GenericResource) {
            return false;
        }

        // Ensure we have an entity instance with required methods
        if (!$resource instanceof EntityInterface) {
            return false;
        }

        $fk_id = $resource->getId();
        $team = $teamUser->getTeam();
        $res_class = $this->getResourceClass($resource);

        if (in_array($res_class, self::ITEM_ENTITIES)) {
            $teamsRepo = 'Teams\Entity\TeamResource';
            $fk = 'resource';
            $criteria = ['team' => $team->getId(), $fk => $fk_id];
        } elseif ($res_class == 'Omeka\Entity\Site') {
            $teamsRepo = 'Teams\Entity\TeamSite';
            $fk = 'site';
            $criteria = ['team' => $team->getId(), $fk => $fk_id];
        } elseif ($res_class == 'Omeka\Entity\SitePage') {
            $teamsRepo = 'Teams\Entity\TeamSite';
            $fk = 'site';
            $fk_id = $resource->getSite()->getId();
            $criteria = ['team' => $team->getId(), $fk => $fk_id];
        } elseif ($res_class == 'Omeka\Entity\ResourceTemplate') {
            $teamsRepo = 'Teams\Entity\TeamResourceTemplate';
            $fk = 'resource_template';
            $criteria = ['team' => $team->getId(), $fk => $fk_id];
        } elseif ($res_class == 'Teams\Entity\TeamResource') {
            $teamsRepo = 'Teams\Entity\TeamResource';
            $fk = 'resource';
            $fk_id = $resource->getResource()->getId();
            $criteria = ['team' => $team->getId(), $fk => $fk_id];
        } else {
            // Classes this method does not list (Asset, TeamAsset, and
            // anything outside the two policed domains) are not verifiable
            // here, so they are not in the team.
            return false;
        }
        $team_resource = $this->entityManager->getRepository($teamsRepo)
            ->findOneBy($criteria);

        return (bool) $team_resource;
    }

    /**
     * Returns the class name of a resource, handling both entity instances and ACL resources.
     *
     * When the resource implements ResourceInterface (e.g., GenericResource), uses getResourceId()
     * to get the resource identifier (typically a class name).
     * For entity instances, returns the fully qualified class name.
     *
     * @param mixed $resource
     * @return string The class name or resource identifier
     */
    private function getResourceClass($resource): string
    {
        // If it's an ACL resource (like GenericResource), use its resource ID
        if ($resource instanceof ResourceInterface) {
            return $resource->getResourceId();
        }

        // Otherwise, get the class name directly
        return get_class($resource);
    }
}
