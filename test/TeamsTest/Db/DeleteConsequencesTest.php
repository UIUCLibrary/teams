<?php
namespace TeamsTest\Db;

use Omeka\Entity\User;
use Teams\Service\SitePermissionManager;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * What deleting a team, a site, or a user does to team-derived core state:
 * item site membership (item_site), site permissions (site_permission) and
 * members' default item sites.
 *
 * Teams is meant to be the source of truth for that core state (ADR-004,
 * ADR-017). Deleting a team currently removes Teams' own rows (through
 * Doctrine cascades) but runs no sync, so the core state the team granted is
 * left behind.
 */
class DeleteConsequencesTest extends DbTestCase
{
    /**
     * Builds a team that grants one site, with one item and one member.
     *
     * The item is created before the site joins the team, so the team-site
     * sync puts it on the site; the member joins afterwards, so the team-user
     * sync grants them a site permission.
     *
     * @return array{team: \Teams\Api\Representation\TeamRepresentation, site: \Omeka\Api\Representation\SiteRepresentation, itemId: int, user: User}
     */
    private function teamWithSiteItemAndMember(): array
    {
        $team = $this->createTeam();
        $itemId = $this->createItem([$team->id()])->id();
        $site = $this->createSite([$team->id()]);
        $user = $this->createUser('editor');
        $this->addUserToTeam($user, $team, $this->createTeamRole(TeamRolePermissions::ALL), true);
        $this->clearEntityManager();

        $this->assertSame(1, $this->itemSiteCount([$itemId], $site->id()), 'Precondition: the item is on the team site.');
        $this->assertArrayHasKey($user->getId(), $this->sitePermissionRoles([$user->getId()], $site->id()), 'Precondition: the member has a permission on the team site.');

        return ['team' => $team, 'site' => $site, 'itemId' => $itemId, 'user' => $user];
    }

    private function countRows(string $table, string $column, int $id): int
    {
        return (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM $table WHERE $column = ?", [$id]);
    }

    /**
     * @return int[]
     */
    private function defaultItemSites(int $userId): array
    {
        $userSettings = $this->getServiceLocator()->get('Omeka\Settings\User');
        return array_map('intval', (array) $userSettings->get('default_item_sites', [], $userId));
    }

    public function testDeletingTeamRemovesItsTeamsRows(): void
    {
        $fixture = $this->teamWithSiteItemAndMember();
        $teamId = $fixture['team']->id();

        $this->api()->delete('team', $teamId);
        $this->clearEntityManager();

        $this->assertSame(0, $this->countRows('team_site', 'team_id', $teamId));
        $this->assertSame(0, $this->countRows('team_user', 'team_id', $teamId));
        $this->assertSame(0, $this->countRows('team_resource', 'team_id', $teamId));
    }

    /**
     * Known bug: deleting a team leaves its items on the sites it granted, although no team grants them any more.
     */
    public function testKnownBugDeletingTeamLeavesItsItemsOnItsSites(): void
    {
        $fixture = $this->teamWithSiteItemAndMember();

        $this->api()->delete('team', $fixture['team']->id());
        $this->clearEntityManager();

        $this->assertSame(1, $this->itemSiteCount([$fixture['itemId']], $fixture['site']->id()));
    }

    /**
     * Known bug: deleting a team leaves its members' site permissions on the sites it granted.
     */
    public function testKnownBugDeletingTeamLeavesMembersSitePermissions(): void
    {
        $fixture = $this->teamWithSiteItemAndMember();
        $userId = $fixture['user']->getId();

        $this->api()->delete('team', $fixture['team']->id());
        $this->clearEntityManager();

        $this->assertArrayHasKey($userId, $this->sitePermissionRoles([$userId], $fixture['site']->id()));
    }

    /**
     * Known bug: deleting a team leaves its sites in its members' default item sites.
     */
    public function testKnownBugDeletingTeamLeavesMembersDefaultItemSites(): void
    {
        $fixture = $this->teamWithSiteItemAndMember();
        $userId = $fixture['user']->getId();
        // Default item sites are recomputed when a user switches team, not
        // when they join one (see testJoiningTeamDoesNotChangeDefaultItemSites).
        $this->getServiceLocator()->get(SitePermissionManager::class)->updateUserDefaultSites($userId);
        $before = $this->defaultItemSites($userId);
        $this->assertContains($fixture['site']->id(), $before, 'Precondition: the team site is a default item site.');

        $this->api()->delete('team', $fixture['team']->id());
        $this->clearEntityManager();

        $this->assertSame($before, $this->defaultItemSites($userId));
    }

    /**
     * Joining a team grants site permissions but leaves default item sites
     * alone; they are recomputed only when the user switches team or is
     * created with update_default_sites.
     */
    public function testJoiningTeamDoesNotChangeDefaultItemSites(): void
    {
        $fixture = $this->teamWithSiteItemAndMember();

        $this->assertSame([], $this->defaultItemSites($fixture['user']->getId()));
    }

    public function testDeletingSiteRemovesItsTeamSiteRowsAndItemMemberships(): void
    {
        $fixture = $this->teamWithSiteItemAndMember();
        $siteId = $fixture['site']->id();

        $this->api()->delete('sites', $siteId);
        $this->clearEntityManager();

        $this->assertSame(0, $this->countRows('team_site', 'site_id', $siteId));
        $this->assertSame(0, $this->countRows('item_site', 'site_id', $siteId));
        $this->assertSame(0, $this->countRows('site_permission', 'site_id', $siteId));
    }

    public function testDeletingUserRemovesTheirMembershipsAndSitePermissions(): void
    {
        $fixture = $this->teamWithSiteItemAndMember();
        $userId = $fixture['user']->getId();

        $this->api()->delete('users', $userId);
        $this->clearEntityManager();

        $this->assertSame(0, $this->countRows('team_user', 'user_id', $userId));
        $this->assertSame(0, $this->countRows('site_permission', 'user_id', $userId));
    }

    public function testDeletingItemRemovesItsTeamResourceRows(): void
    {
        $fixture = $this->teamWithSiteItemAndMember();

        $this->api()->delete('items', $fixture['itemId']);
        $this->clearEntityManager();

        $this->assertSame(0, $this->countRows('team_resource', 'resource_id', $fixture['itemId']));
    }
}
