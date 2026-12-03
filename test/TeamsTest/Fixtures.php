<?php
namespace TeamsTest;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Laminas\Authentication\Storage\NonPersistent;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Authentication\Storage\DoctrineWrapper;
use Omeka\Entity\User;
use Teams\Api\Representation\TeamRepresentation;
use Teams\Api\Representation\TeamRoleRepresentation;
use Teams\Entity\TeamUser;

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
    /**
     * Team role permissions granting every Teams capability.
     */
    public const ALL_PERMISSIONS = [
        'can_add_users' => 1,
        'can_add_items' => 1,
        'can_add_itemsets' => 1,
        'can_modify_resources' => 1,
        'can_delete_resources' => 1,
        'can_add_site_pages' => 1,
    ];

    /**
     * Team role permissions granting no Teams capability.
     */
    public const NO_PERMISSIONS = [
        'can_add_users' => 0,
        'can_add_items' => 0,
        'can_add_itemsets' => 0,
        'can_modify_resources' => 0,
        'can_delete_resources' => 0,
        'can_add_site_pages' => 0,
    ];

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
     * manager, so it stays valid after clearEntityManager().
     *
     * @param User|int $user
     */
    protected function login($user): void
    {
        $storage = $this->getServiceLocator()->get('Omeka\AuthenticationService')->getStorage();
        $storage->clear();
        $storage->getStorage()->write($user instanceof User ? $user->getId() : $user);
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
     * Creates an active core Omeka user.
     *
     * @param string $role Core Omeka role, e.g. 'editor' or 'global_admin'.
     * @param string|null $name
     * @return User
     */
    protected function createUser(string $role = 'editor', ?string $name = null): User
    {
        $name = $name ?? $this->uniqueName('user');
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
        $name = $name ?? $this->uniqueName('team');
        return $this->api()->create('team', [
            'o:name' => $name,
            'o:description' => 'Fixture team ' . $name,
        ])->getContent();
    }

    /**
     * @param array $permissions Map of team role permission flags; see
     *     ALL_PERMISSIONS. Unspecified flags default to 0.
     * @param string|null $name
     * @return TeamRoleRepresentation
     */
    protected function createTeamRole(array $permissions = [], ?string $name = null): TeamRoleRepresentation
    {
        return $this->api()->create('team-role', [
            'o:name' => $name ?? $this->uniqueName('role'),
            'comment' => 'Fixture team role',
        ] + $permissions + self::NO_PERMISSIONS)->getContent();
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
            $this->entityManager()->getRepository(TeamUser::class)
                ->findOneBy(['team' => $team->id(), 'user' => $userId])
                ->setCurrent(true);
            $this->entityManager()->flush();
        }
    }

    /**
     * Creates a site, optionally assigned to teams.
     *
     * @param int[] $teamIds
     * @param string|null $slug
     * @return SiteRepresentation
     */
    protected function createSite(array $teamIds = [], ?string $slug = null): SiteRepresentation
    {
        $slug = $slug ?? $this->uniqueName('site');
        return $this->api()->create('sites', [
            'o:title' => 'Fixture site ' . $slug,
            'o:slug' => $slug,
            'o:theme' => 'default',
            'o:is_public' => false,
            'team' => $teamIds,
        ])->getContent();
    }
}
