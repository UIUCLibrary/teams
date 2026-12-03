<?php
namespace TeamsTest\Db;

use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Searching team memberships through the team-user API adapter.
 */
class TeamUserApiTest extends DbTestCase
{
    /**
     * A team-user search with no criteria is valid and returns every
     * membership, across all teams.
     */
    public function testSearchWithoutCriteriaReturnsEveryMembership(): void
    {
        $manager = $this->createTeamRole(TeamRolePermissions::ALL);
        $viewer = $this->createTeamRole(TeamRolePermissions::NONE);
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $this->addUserToTeam($this->createUser('site_admin'), $teamA, $manager);
        $this->addUserToTeam($this->createUser('site_admin'), $teamA, $manager);
        $this->addUserToTeam($this->createUser('site_admin'), $teamB, $viewer);
        $this->addUserToTeam($this->createUser('site_admin'), $teamB, $viewer);
        $membershipCount = (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM team_user');

        $response = $this->api()->search('team-user', []);

        $this->assertSame($membershipCount, $response->getTotalResults());
    }
}
