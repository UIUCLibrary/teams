<?php

namespace TeamsTest\Db;

use Laminas\View\Renderer\RendererInterface;
use Laminas\View\Resolver\ResolverInterface;
use Omeka\Entity\User;
use Teams\Api\Representation\TeamRepresentation;
use Teams\Api\Representation\TeamRoleRepresentation;
use Teams\Service\TeamPermissionChecker;
use Teams\View\Helper\TeamPermission;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Pins the approved policy table through the teamPermission() view
 * helper: the helper is built with the real checker from the service
 * locator and a stub view reporting the user as identity, so the table
 * is asserted exactly as templates see it.
 */
class TeamPermissionViewHelperTest extends DbTestCase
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
     * Builds a helper whose view reports the given identity.
     *
     * @param User|null $identity
     * @return TeamPermission
     */
    private function helperFor($identity): TeamPermission
    {
        $view = new class($identity) implements RendererInterface {
            /**
             * @var User|null
             */
            private $identity;

            /**
             * @param User|null $identity
             */
            public function __construct($identity)
            {
                $this->identity = $identity;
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

            /**
             * @return User|null
             */
            public function identity()
            {
                return $this->identity;
            }
        };
        $helper = new TeamPermission($this->checker);
        $helper->setView($view);
        return $helper;
    }

    /**
     * Creates a user whose current team is $this->team with the given role.
     *
     * @param TeamRoleRepresentation $role
     * @return User
     */
    private function memberWithCurrentTeam(TeamRoleRepresentation $role): User
    {
        $user = $this->createUser('editor');
        $this->addUserToTeam($user, $this->team, $role, true);
        $this->clearEntityManager();
        return $user;
    }

    /**
     * Every action/domain pair the checker answers from the domain table.
     *
     * @return array<int, array{string, string}>
     */
    private function allPairs(): array
    {
        $pairs = [];
        foreach (TeamPermissionChecker::DOMAINS as $domain) {
            foreach (TeamPermissionChecker::ACTIONS as $action) {
                $pairs[] = [$action, $domain];
            }
        }
        return $pairs;
    }

    /**
     * A member whose role grants every flag is allowed the flag cells, and
     * denied the global_admin cells (team add/delete, role add/update/delete).
     */
    public function testAllPermissionsMemberFollowsTheTable(): void
    {
        $helper = $this->helperFor($this->memberWithCurrentTeam($this->allPermissions));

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
            $this->assertTrue(
                $helper->isAllowed($action, $domain),
                sprintf('flag on: %s %s', $action, $domain)
            );
        }

        foreach ([['add', 'team'], ['delete', 'team'], ['add', 'role'], ['update', 'role'], ['delete', 'role']] as [$action, $domain]) {
            $this->assertFalse(
                $helper->isAllowed($action, $domain),
                sprintf('global_admin cell denied to a member: %s %s', $action, $domain)
            );
        }
    }

    /**
     * A member whose role grants no flag is denied every pair, with a
     * strict false (never null) even where the flag column reads null.
     */
    public function testNoPermissionsMemberIsDeniedEverywhere(): void
    {
        $helper = $this->helperFor($this->memberWithCurrentTeam($this->noPermissions));

        foreach ($this->allPairs() as [$action, $domain]) {
            $this->assertFalse(
                $helper->isAllowed($action, $domain),
                sprintf('flag off: %s %s', $action, $domain)
            );
        }
    }

    /**
     * The global admin is allowed every pair.
     */
    public function testGlobalAdminIsAllowedEverywhere(): void
    {
        $helper = $this->helperFor($this->createUser('global_admin'));

        foreach ($this->allPairs() as [$action, $domain]) {
            $this->assertTrue(
                $helper->isAllowed($action, $domain),
                sprintf('global admin: %s %s', $action, $domain)
            );
        }
    }

    /**
     * The create action behaves like add.
     */
    public function testCreateBehavesLikeAdd(): void
    {
        $allowed = $this->helperFor($this->memberWithCurrentTeam($this->allPermissions));
        $this->assertTrue($allowed->isAllowed('create', 'resource'));

        $denied = $this->helperFor($this->memberWithCurrentTeam($this->noPermissions));
        $this->assertFalse($denied->isAllowed('create', 'resource'));
    }

    /**
     * An explicit team id is honoured: allowed for the member's own team,
     * denied for a team they have no membership in.
     */
    public function testExplicitTeamIdRequiresMembership(): void
    {
        $user = $this->memberWithCurrentTeam($this->allPermissions);
        $otherTeam = $this->createTeam();

        $this->assertTrue($this->helperFor($user)->isAllowed('add', 'resource', $this->team->id()));
        $this->assertFalse($this->helperFor($user)->isAllowed('add', 'resource', $otherTeam->id()));
    }

    /**
     * Without a logged-in identity the helper answers false.
     */
    public function testIsAllowedIsFalseWithoutIdentity(): void
    {
        $this->assertFalse($this->helperFor(null)->isAllowed('add', 'resource'));
    }
}
