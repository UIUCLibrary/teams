<?php
namespace TeamsTest\Db;

use Omeka\Module\Manager as ModuleManager;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Verifies the DB test harness itself: Teams installed, fixtures, identity.
 */
class HarnessTest extends DbTestCase
{
    public function testTeamsModuleIsActive(): void
    {
        $module = $this->getServiceLocator()->get('Omeka\ModuleManager')->getModule('Teams');

        $this->assertSame(ModuleManager::STATE_ACTIVE, $module->getState());
    }

    public function testTestsStartAuthenticatedAsGlobalAdmin(): void
    {
        $this->assertSame('global_admin', $this->currentUser()->getRole());
    }

    public function testFixturesCreateTeamMembership(): void
    {
        $team = $this->createTeam();
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $user = $this->createUser('editor');

        $this->addUserToTeam($user, $team, $role, true);
        $this->clearEntityManager();

        $memberships = $this->api()->search('team-user', ['user' => $user->getId()])->getContent();
        $this->assertCount(1, $memberships);
    }

    public function testEachTestStartsWithNoFixtureTeams(): void
    {
        $this->assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM team'));
    }

    public function testLoginSwitchesIdentityAndSurvivesClearingTheEntityManager(): void
    {
        $user = $this->createUser('editor');

        $this->login($user);
        $this->clearEntityManager();

        $this->assertSame($user->getId(), $this->currentUser()->getId());
    }
}
