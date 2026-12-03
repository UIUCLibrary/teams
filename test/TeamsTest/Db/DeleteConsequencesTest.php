<?php
namespace TeamsTest\Db;

use Omeka\Entity\User;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * What deleting a team, a site, or a user does to team-derived core state:
 * item site membership (item_site), site permissions (site_permission) and
 * members' default item sites.
 *
 * Teams is the source of truth for that core state (ADR-004, ADR-016): the
 * core projection removes whatever a deleted team, site or membership
 * granted, so the core tables stay valid if Teams is turned off.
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

    public function testDeletingTeamRemovesItsItemsFromItsSites(): void
    {
        $fixture = $this->teamWithSiteItemAndMember();

        $this->api()->delete('team', $fixture['team']->id());
        $this->clearEntityManager();

        $this->assertSame(0, $this->itemSiteCount([$fixture['itemId']], $fixture['site']->id()));
    }

    public function testDeletingTeamRevokesMembersSitePermissions(): void
    {
        $fixture = $this->teamWithSiteItemAndMember();
        $userId = $fixture['user']->getId();

        $this->api()->delete('team', $fixture['team']->id());
        $this->clearEntityManager();

        $this->assertSame([], $this->sitePermissionRoles([$userId], $fixture['site']->id()));
    }

    public function testDeletingTeamRemovesItsSitesFromMembersDefaultItemSites(): void
    {
        $fixture = $this->teamWithSiteItemAndMember();
        $userId = $fixture['user']->getId();

        $this->api()->delete('team', $fixture['team']->id());
        $this->clearEntityManager();

        $this->assertSame([], $this->defaultItemSites($userId));
    }

    /**
     * Default item sites follow the user's current team (ADR-019).
     */
    public function testJoiningTeamAsCurrentSetsDefaultItemSitesToItsSites(): void
    {
        $fixture = $this->teamWithSiteItemAndMember();

        $this->assertSame([$fixture['site']->id()], $this->defaultItemSites($fixture['user']->getId()));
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
        $this->assertSame([], $this->defaultItemSites($fixture['user']->getId()));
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
