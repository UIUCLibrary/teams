<?php
namespace TeamsTest;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManager;
use Laminas\Authentication\Storage\NonPersistent;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Authentication\Storage\DoctrineWrapper;
use Omeka\Entity\Asset;
use Omeka\Entity\Resource;
use Omeka\Entity\User;
use Teams\Api\Representation\TeamRepresentation;
use Teams\Api\Representation\TeamRoleRepresentation;
use Teams\Entity\Team;
use Teams\Entity\TeamAsset;
use Teams\Entity\TeamResource;
use Teams\Entity\TeamUser;
use Teams\Service\CoreProjectionSync;

/**
 * Fixture and identity helpers shared by the Teams DB and HTTP test cases.
 *
 * Fixtures for Teams' own records (teams, roles, memberships, team sites)
 * are created through the Omeka API, as real requests would. Core users are
 * created directly with the entity manager, because the Teams listener on
 * user creation expects form-only keys and is itself under test elsewhere.
 */
trait Fixtures
{
    private static int $fixtureCounter = 0;

    /**
     * Returns the service locator of the application under test.
     *
     * @return ServiceLocatorInterface
     */
    abstract protected function getServiceLocator(): ServiceLocatorInterface;

    protected function api(): ApiManager
    {
        return $this->getServiceLocator()->get('Omeka\ApiManager');
    }

    protected function entityManager(): EntityManager
    {
        return $this->getServiceLocator()->get('Omeka\EntityManager');
    }

    protected function connection(): Connection
    {
        return $this->getServiceLocator()->get('Omeka\Connection');
    }

    /**
     * Returns a name unique within the test run.
     *
     * @param string $prefix
     * @return string
     */
    protected function uniqueName(string $prefix): string
    {
        return sprintf('%s-%d', $prefix, ++self::$fixtureCounter);
    }

    /**
     * Replaces the session-backed identity storage with an in-memory one.
     *
     * Omeka stores the identity in the PHP session, which is unavailable
     * under the CLI; tests log in by writing a user id to this storage.
     */
    protected function useInMemoryIdentityStorage(): void
    {
        $auth = $this->getServiceLocator()->get('Omeka\AuthenticationService');
        $auth->setStorage(new DoctrineWrapper(
            new NonPersistent(),
            $this->entityManager()->getRepository(User::class)
        ));
    }

    /**
     * Authenticates as the given user for subsequent API calls and ACL checks.
     *
     * The identity is stored by id and reloaded from the current entity
     * manager, so it stays valid after clearEntityManager(). User settings
     * are bound to the same user, as for a logged-in request.
     *
     * @param User|int $user
     */
    protected function login($user): void
    {
        $userId = $user instanceof User ? $user->getId() : $user;
        $storage = $this->getServiceLocator()->get('Omeka\AuthenticationService')->getStorage();
        $storage->clear();
        $storage->getStorage()->write($userId);
        // Omeka binds user settings to the identity while bootstrapping a
        // request (Omeka\Mvc\MvcListeners::bootstrapLocale), before tests log in.
        $this->getServiceLocator()->get('Omeka\Settings\User')->setTargetId($userId);
    }

    /**
     * Authenticates as the global admin created by the Omeka installer.
     */
    protected function loginAsAdmin(): void
    {
        $admin = $this->entityManager()->getRepository(User::class)
            ->findOneBy(['email' => 'admin@example.com']);
        $this->login($admin);
    }

    protected function logout(): void
    {
        $this->getServiceLocator()->get('Omeka\AuthenticationService')->clearIdentity();
    }

    /**
     * Returns the currently authenticated user, if any.
     *
     * @return User|null
     */
    protected function currentUser(): ?User
    {
        return $this->getServiceLocator()->get('Omeka\AuthenticationService')->getIdentity();
    }

    /**
     * Detaches every managed entity, then reloads the current identity.
     *
     * Use this before asserting on state that must be read back from the
     * database rather than from Doctrine's identity map.
     */
    protected function clearEntityManager(): void
    {
        $user = $this->currentUser();
        $userId = $user ? $user->getId() : null;
        $this->entityManager()->clear();
        $userId ? $this->login($userId) : $this->logout();
    }

    /**
     * Applies team-link changes made directly with the entity manager.
     *
     * Writes through the API apply the core projection automatically
     * (Teams\Api\Manager); fixtures that bypass the API must call this.
     */
    protected function applyProjection(): void
    {
        $this->getServiceLocator()->get(CoreProjectionSync::class)->flushPending();
    }

    /**
     * Creates an active core Omeka user.
     *
     * @param string $role Core Omeka role, e.g. 'editor' or 'global_admin'.
     * @param string|null $name
     * @return User
     */
    protected function createUser(string $role = 'editor', ?string $name = null): User
    {
        $name ??= $this->uniqueName('user');
        $user = new User();
        $user->setEmail($name . '@example.com');
        $user->setName($name);
        $user->setRole($role);
        $user->setIsActive(true);
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();
        return $user;
    }

    /**
     * @param string|null $name
     * @return TeamRepresentation
     */
    protected function createTeam(?string $name = null): TeamRepresentation
    {
        $name ??= $this->uniqueName('team');
        return $this->api()->create('team', [
            'o:name' => $name,
            'o:description' => 'Fixture team ' . $name,
        ])->getContent();
    }

    /**
     * @param array $permissions Map of team role permission flags; see
     *     TeamRolePermissions. Unspecified flags default to 0.
     * @param string|null $name
     * @return TeamRoleRepresentation
     */
    protected function createTeamRole(array $permissions = [], ?string $name = null): TeamRoleRepresentation
    {
        return $this->api()->create('team-role', [
            'o:name' => $name ?? $this->uniqueName('role'),
            'comment' => 'Fixture team role',
        ] + $permissions + TeamRolePermissions::NONE)->getContent();
    }

    /**
     * Adds a user to a team with the given role, through the team-user adapter.
     *
     * @param User|int $user
     * @param TeamRepresentation $team
     * @param TeamRoleRepresentation $role
     * @param bool $current Whether this becomes the user's current team.
     */
    protected function addUserToTeam($user, TeamRepresentation $team, TeamRoleRepresentation $role, bool $current = false): void
    {
        $userId = $user instanceof User ? $user->getId() : $user;
        $this->api()->create('team-user', [
            'team' => $team->id(),
            'user' => $userId,
            'role' => $role->id(),
        ]);
        if ($current) {
            $teamUser = $this->entityManager()->getRepository(TeamUser::class)
                ->findOneBy(['team' => $team->id(), 'user' => $userId]);
            $maxRank = (int) $this->entityManager()->getConnection()->fetchOne(
                'SELECT COALESCE(MAX(current_rank), 0) FROM team_user WHERE user_id = ?',
                [$userId]
            );
            $teamUser->setCurrentRank($maxRank + 1);
            $this->entityManager()->flush();
            $this->applyProjection();
        }
    }

    /**
     * Creates a site, optionally assigned to teams.
     *
     * @param int[] $teamIds
     * @param string|null $slug
     * @param bool $isPublic Whether the site is public (defaults to private)
     * @return SiteRepresentation
     */
    protected function createSite(array $teamIds = [], ?string $slug = null, bool $isPublic = false): SiteRepresentation
    {
        $slug ??= $this->uniqueName('site');
        return $this->api()->create('sites', [
            'o:title' => 'Fixture site ' . $slug,
            'o:slug' => $slug,
            'o:theme' => 'default',
            'o:is_public' => $isPublic,
            'team' => $teamIds,
        ])->getContent();
    }

    /**
     * Creates an item, optionally belonging to teams.
     *
     * Team membership is recorded directly as team_resource rows, without
     * going through the Teams item-create listener; the core projection then
     * puts the item on its teams' sites.
     *
     * @param int[] $teamIds
     * @param string|null $title Optional title for the item (stored as dcterms:title)
     * @return ItemRepresentation
     */
    protected function createItem(array $teamIds = [], ?string $title = null): ItemRepresentation
    {
        $payload = $title === null ? [] : ['dcterms:title' => [['property_id' => 'auto', 'type' => 'literal', '@value' => $title]]];
        $item = $this->api()->create('items', $payload)->getContent();
        $this->addResourceToTeams($item->id(), $teamIds);
        return $item;
    }

    /**
     * Records a resource as belonging to teams by persisting team_resource rows.
     *
     * @param int $resourceId
     * @param int[] $teamIds
     */
    protected function addResourceToTeams(int $resourceId, array $teamIds): void
    {
        if (!$teamIds) {
            return;
        }
        $entityManager = $this->entityManager();
        $resource = $entityManager->find(Resource::class, $resourceId);
        foreach ($teamIds as $teamId) {
            $entityManager->persist(new TeamResource($entityManager->find(Team::class, $teamId), $resource));
        }
        $entityManager->flush();
        $this->applyProjection();
    }

    /**
     * Creates a core Omeka asset directly with the entity manager.
     *
     * @param string|null $name
     * @return Asset
     */
    protected function createAsset(?string $name = null): Asset
    {
        $name ??= $this->uniqueName('asset');
        $asset = new Asset();
        $asset->setName($name);
        $asset->setMediaType('image/png');
        $asset->setStorageId($this->uniqueName('storage'));
        $asset->setExtension('png');
        $this->entityManager()->persist($asset);
        $this->entityManager()->flush();
        return $asset;
    }

    /**
     * Records an asset as belonging to teams by persisting team_asset rows.
     *
     * @param int $assetId
     * @param int[] $teamIds
     */
    protected function addAssetToTeams(int $assetId, array $teamIds): void
    {
        if (!$teamIds) {
            return;
        }
        $entityManager = $this->entityManager();
        $asset = $entityManager->find(Asset::class, $assetId);
        foreach ($teamIds as $teamId) {
            $entityManager->persist(new TeamAsset($entityManager->find(Team::class, $teamId), $asset));
        }
        $entityManager->flush();
    }

    /**
     * Counts team_asset rows for an asset, optionally limited to one team.
     *
     * @param int $assetId
     * @param int|null $teamId
     */
    protected function countTeamAssets(int $assetId, ?int $teamId = null): int
    {
        if ($teamId === null) {
            return (int) $this->connection()->fetchOne(
                'SELECT COUNT(*) FROM team_asset WHERE asset_id = ?',
                [$assetId]
            );
        }
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team_asset WHERE asset_id = ? AND team_id = ?',
            [$assetId, $teamId]
        );
    }

    /**
     * Counts team_resource rows linking a resource to teams, read back from
     * the database.
     *
     * The entity manager is cleared first, so the counts come from the
     * database rather than from Doctrine's identity map.
     *
     * @param int $resourceId
     * @return array<int, int> Team id mapped to row count.
     */
    protected function teamResourceRows(int $resourceId): array
    {
        $this->clearEntityManager();
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT team_id, COUNT(*) AS rows_linked FROM team_resource WHERE resource_id = ? GROUP BY team_id ORDER BY team_id',
            [$resourceId]
        );
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['team_id']] = (int) $row['rows_linked'];
        }
        return $counts;
    }

    /**
     * Submits the team edit form: replaces a team's sites and members.
     *
     * The real form always sends the team's full o:team_sites and
     * o:team_users lists, and TeamAdapter treats a missing list as empty, so
     * callers must pass every member the team should keep. Afterwards the
     * entity manager is cleared, so reads come from the database as they
     * would in the next request.
     *
     * @param TeamRepresentation $team
     * @param int[] $siteIds
     * @param array<int, TeamRoleRepresentation> $memberRoles Team role by user id.
     */
    protected function submitTeamForm(TeamRepresentation $team, array $siteIds, array $memberRoles = []): void
    {
        $teamUsers = [];
        foreach ($memberRoles as $userId => $role) {
            $teamUsers[] = [
                'o:user' => ['o:id' => $userId],
                'o:team_role' => ['o:id' => $role->id()],
            ];
        }
        $this->api()->update('team', $team->id(), [
            'o:name' => $team->name(),
            'o:description' => $team->description(),
            'o:team_sites' => $siteIds,
            'o:team_users' => $teamUsers,
        ]);
        $this->clearEntityManager();
    }

    /**
     * Submits the site edit form with the given Teams selection.
     *
     * Afterwards the entity manager is cleared, so reads come from the
     * database as they would in the next request.
     *
     * @param SiteRepresentation $site
     * @param int[]|null $teamIds Null is what the form sends when no team
     *     checkbox is checked.
     */
    protected function submitSiteForm(SiteRepresentation $site, ?array $teamIds): void
    {
        $this->api()->update('sites', $site->id(), [
            'o:title' => $site->title(),
            'o:slug' => $site->slug(),
            'o:theme' => 'default',
            'o:is_public' => false,
            'team' => $teamIds,
        ]);
        $this->clearEntityManager();
    }

    /**
     * Returns the site_permission roles the given users hold on a site.
     *
     * @param int[] $userIds
     * @param int $siteId
     * @return array<int, string> Site role keyed by user id.
     */
    protected function sitePermissionRoles(array $userIds, int $siteId): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT user_id, role FROM site_permission WHERE user_id IN (?) AND site_id = ? ORDER BY user_id',
            [$userIds, $siteId],
            [Connection::PARAM_INT_ARRAY, ParameterType::INTEGER]
        );
        $roles = [];
        foreach ($rows as $row) {
            $roles[(int) $row['user_id']] = $row['role'];
        }
        return $roles;
    }

    /**
     * Counts the given items' item_site memberships on a site.
     *
     * @param int[] $itemIds
     * @param int $siteId
     * @return int
     */
    protected function itemSiteCount(array $itemIds, int $siteId): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM item_site WHERE item_id IN (?) AND site_id = ?',
            [$itemIds, $siteId],
            [Connection::PARAM_INT_ARRAY, ParameterType::INTEGER]
        );
    }
}
