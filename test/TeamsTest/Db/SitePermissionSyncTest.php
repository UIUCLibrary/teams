<?php
namespace TeamsTest\Db;

use Doctrine\DBAL\Connection;
use Teams\Service\SitePermissionManager;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Rebuilding Omeka site permissions from team memberships.
 */
class SitePermissionSyncTest extends DbTestCase
{
    /**
     * SitePermissionManager::syncAllSitePermissions() gives every team member
     * exactly one site_permission row on each of their team's sites, and none
     * on other teams' sites. A team role with can_add_site_pages grants the
     * site 'admin' role; any other team role grants 'viewer'.
     */
    public function testSyncAllSitePermissionsGrantsEachMemberTheirRoleOnlyOnTheirTeamSites(): void
    {
        $managerRole = $this->createTeamRole(TeamRolePermissions::ALL);
        $viewerRole = $this->createTeamRole(TeamRolePermissions::NONE);
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $siteA = $this->createSite();
        $siteB = $this->createSite();
        $teamAUsers = [$this->createUser('site_admin'), $this->createUser('site_admin')];
        $teamBUsers = [$this->createUser('site_admin'), $this->createUser('site_admin')];
        foreach ($teamAUsers as $user) {
            $this->addUserToTeam($user, $teamA, $managerRole);
        }
        foreach ($teamBUsers as $user) {
            $this->addUserToTeam($user, $teamB, $viewerRole);
        }
        $this->api()->create('team-site', ['team' => $teamA->id(), 'site' => $siteA->id()]);
        $this->api()->create('team-site', ['team' => $teamB->id(), 'site' => $siteB->id()]);

        $userIds = [];
        $expected = [];
        foreach ($teamAUsers as $user) {
            $userIds[] = $user->getId();
            $expected[$user->getId() . ':' . $siteA->id()] = 'admin';
        }
        foreach ($teamBUsers as $user) {
            $userIds[] = $user->getId();
            $expected[$user->getId() . ':' . $siteB->id()] = 'viewer';
        }
        $siteIds = [$siteA->id(), $siteB->id()];
        $this->connection()->executeStatement(
            'DELETE FROM site_permission WHERE user_id IN (?) AND site_id IN (?)',
            [$userIds, $siteIds],
            [Connection::PARAM_INT_ARRAY, Connection::PARAM_INT_ARRAY]
        );
        $this->clearEntityManager();

        $this->getServiceLocator()->get(SitePermissionManager::class)->syncAllSitePermissions();

        $actual = [];
        foreach ($siteIds as $siteId) {
            foreach ($this->sitePermissionRoles($userIds, $siteId) as $userId => $role) {
                $actual[$userId . ':' . $siteId] = $role;
            }
        }
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }
}
