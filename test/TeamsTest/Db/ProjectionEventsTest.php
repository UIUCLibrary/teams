<?php
namespace TeamsTest\Db;

use Laminas\EventManager\EventInterface;
use Teams\Entity\TeamResource;
use Teams\Entity\TeamSite;
use Teams\Entity\TeamUser;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * The entity events that core-projection syncing relies on (ADR-016).
 *
 * Omeka re-broadcasts Doctrine lifecycle events as entity.persist.post and
 * entity.remove.post, identified by entity class. These tests pin which
 * ways of writing team links fire them, including the gaps: rows removed by
 * database-level ON DELETE CASCADE fire nothing.
 */
class ProjectionEventsTest extends DbTestCase
{
    /**
     * @var string[] Recorded "Class event" strings, e.g. "TeamSite remove".
     */
    private array $recorded = [];

    /**
     * @var array<array{0: string, 1: string, 2: callable}>
     */
    private array $listeners = [];

    public function setUp(): void
    {
        parent::setUp();
        $shared = $this->getServiceLocator()->get('SharedEventManager');
        foreach ([TeamResource::class, TeamSite::class, TeamUser::class] as $class) {
            foreach (['entity.persist.post' => 'persist', 'entity.remove.post' => 'remove'] as $event => $label) {
                $listener = function (EventInterface $e) use ($label) {
                    $this->recorded[] = (new \ReflectionClass($e->getTarget()))->getShortName() . ' ' . $label;
                };
                $shared->attach($class, $event, $listener);
                $this->listeners[] = [$class, $event, $listener];
            }
        }
    }

    public function tearDown(): void
    {
        $shared = $this->getServiceLocator()->get('SharedEventManager');
        foreach ($this->listeners as [$class, $event, $listener]) {
            $shared->detach($listener, $class, $event);
        }
        parent::tearDown();
    }

    /**
     * Runs an operation and returns the team-link events it fired, counted.
     *
     * @param callable $operation
     * @return array<string, int>
     */
    private function eventsDuring(callable $operation): array
    {
        $this->recorded = [];
        $operation();
        $counts = array_count_values($this->recorded);
        ksort($counts);
        return $counts;
    }

    public function testCreatingItemWithTeamFiresTeamResourcePersist(): void
    {
        $team = $this->createTeam();

        $events = $this->eventsDuring(fn () => $this->api()->create('items', ['team' => [$team->id()]]));

        $this->assertSame(['TeamResource persist' => 1], $events);
    }

    public function testUpdatingItemWithAddTeamFiresTeamResourcePersist(): void
    {
        $team = $this->createTeam();
        $item = $this->createItem();

        $events = $this->eventsDuring(fn () => $this->api()->update('items', $item->id(), ['add_team' => [$team->id()]], [], ['isPartial' => true]));

        $this->assertSame(['TeamResource persist' => 1], $events);
    }

    public function testTeamSiteApiFiresPersistAndRemove(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite();

        $created = $this->eventsDuring(fn () => $this->api()->create('team-site', ['team' => $team->id(), 'site' => $site->id()]));
        $deleted = $this->eventsDuring(fn () => $this->api()->delete('team-site', ['team' => $team->id(), 'site' => $site->id()]));

        $this->assertSame(['TeamSite persist' => 1], $created);
        $this->assertSame(['TeamSite remove' => 1], $deleted);
    }

    public function testTeamUserApiFiresPersistAndRemove(): void
    {
        $team = $this->createTeam();
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $user = $this->createUser();

        $created = $this->eventsDuring(fn () => $this->api()->create('team-user', ['team' => $team->id(), 'user' => $user->getId(), 'role' => $role->id()]));
        $deleted = $this->eventsDuring(fn () => $this->api()->delete('team-user', ['team' => $team->id(), 'user' => $user->getId()]));

        $this->assertSame(['TeamUser persist' => 1], $created);
        $this->assertSame(['TeamUser remove' => 1], $deleted);
    }

    public function testTeamFormAddingSiteAndMemberFiresPersists(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite();
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $user = $this->createUser();

        $events = $this->eventsDuring(fn () => $this->submitTeamForm($team, [$site->id()], [$user->getId() => $role]));

        $this->assertSame(['TeamSite persist' => 1, 'TeamUser persist' => 1], $events);
    }

    public function testDeletingTeamFiresRemoveForEveryTeamLink(): void
    {
        $team = $this->createTeam();
        $this->createItem([$team->id()]);
        $this->createSite([$team->id()]);
        $this->addUserToTeam($this->createUser(), $team, $this->createTeamRole(TeamRolePermissions::ALL));
        $this->clearEntityManager();

        $events = $this->eventsDuring(fn () => $this->api()->delete('team', $team->id()));

        $this->assertSame(['TeamResource remove' => 1, 'TeamSite remove' => 1, 'TeamUser remove' => 1], $events);
    }

    /**
     * Gap: team_site rows go with the site through ON DELETE CASCADE, so
     * no remove event fires for them. Core removes the site's item_site and
     * site_permission rows itself; members' default item sites are not
     * cleaned up.
     */
    public function testDeletingSiteFiresNoTeamSiteRemove(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite([$team->id()]);
        $this->clearEntityManager();

        $events = $this->eventsDuring(fn () => $this->api()->delete('sites', $site->id()));

        $this->assertSame([], $events);
        $this->assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM team_site WHERE site_id = ?', [$site->id()]));
    }

    /**
     * Gap: team_user rows go with the user through ON DELETE CASCADE, so
     * no remove event fires for them.
     */
    public function testDeletingUserFiresNoTeamUserRemove(): void
    {
        $team = $this->createTeam();
        $user = $this->createUser();
        $this->addUserToTeam($user, $team, $this->createTeamRole(TeamRolePermissions::ALL));
        $this->clearEntityManager();

        $events = $this->eventsDuring(fn () => $this->api()->delete('users', $user->getId()));

        $this->assertSame([], $events);
        $this->assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM team_user WHERE user_id = ?', [$user->getId()]));
    }
}
