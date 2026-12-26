<?php
namespace TeamsTest\Db;

use Laminas\EventManager\EventManager;
use Laminas\Mvc\MvcEvent;
use Omeka\Entity\Item;
use Omeka\Entity\Site;
use Teams\Entity\Team;
use Teams\Entity\TeamResource;
use Teams\Entity\TeamSite;
use Teams\Service\CoreProjectionSync;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * The core projection: item sites, site permissions and default item sites
 * follow team links (ADR-016, ADR-019, ADR-020).
 */
class CoreProjectionSyncTest extends DbTestCase
{
    private function projection(): CoreProjectionSync
    {
        return $this->getServiceLocator()->get(CoreProjectionSync::class);
    }

    /**
     * @return int[]
     */
    private function defaultItemSites(int $userId): array
    {
        $userSettings = $this->getServiceLocator()->get('Omeka\Settings\User');
        return array_map('intval', (array) $userSettings->get('default_item_sites', [], $userId));
    }

    public function testPlanPreviewsChangesWithoutWritingThem(): void
    {
        $team = $this->createTeam();
        $itemId = $this->createItem([$team->id()])->id();
        $user = $this->createUser();
        $this->addUserToTeam($user, $team, $this->createTeamRole(TeamRolePermissions::ALL), true);
        $site = $this->createSite();
        $this->clearEntityManager();

        $entityManager = $this->entityManager();
        $entityManager->persist(new TeamSite(
            $entityManager->find(Team::class, $team->id()),
            $entityManager->find(Site::class, $site->id())
        ));
        $entityManager->flush();

        $diff = $this->projection()->plan();

        $this->assertSame([$itemId => [$site->id()]], $diff->itemSitesToAdd);
        $this->assertSame([$site->id() => [$user->getId() => 'admin']], $diff->permissionsToAdd);
        $this->assertSame([$user->getId() => [$site->id()]], $diff->defaultItemSites);
        $this->assertSame(0, $this->itemSiteCount([$itemId], $site->id()), 'plan() must not write.');
        $this->assertTrue($this->projection()->hasPending(), 'plan() must not consume pending changes.');

        $applied = $this->projection()->flushPending();

        $this->assertEquals($diff, $applied);
        $this->assertSame(1, $this->itemSiteCount([$itemId], $site->id()));
        $this->assertSame([$user->getId() => 'admin'], $this->sitePermissionRoles([$user->getId()], $site->id()));
        $this->assertSame([$site->id()], $this->defaultItemSites($user->getId()));
        $this->assertFalse($this->projection()->hasPending());
    }

    public function testChangingRoleSitePagesFlagChangesMembersSitePermission(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite([$team->id()]);
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $user = $this->createUser();
        $this->addUserToTeam($user, $team, $role);
        $this->assertSame([$user->getId() => 'admin'], $this->sitePermissionRoles([$user->getId()], $site->id()));

        $this->api()->update('team-role', $role->id(), ['can_administer_sites' => 0], [], ['isPartial' => true]);
        $this->clearEntityManager();

        $this->assertSame([$user->getId() => 'viewer'], $this->sitePermissionRoles([$user->getId()], $site->id()));
    }

    public function testMemberGetsAdminIfAnyOfTheirTeamsRolesCanAddSitePages(): void
    {
        $viewerTeam = $this->createTeam();
        $adminTeam = $this->createTeam();
        $site = $this->createSite([$viewerTeam->id(), $adminTeam->id()]);
        $user = $this->createUser();
        $this->addUserToTeam($user, $viewerTeam, $this->createTeamRole());
        $this->assertSame([$user->getId() => 'viewer'], $this->sitePermissionRoles([$user->getId()], $site->id()));

        $this->addUserToTeam($user, $adminTeam, $this->createTeamRole(TeamRolePermissions::ALL));

        $this->assertSame([$user->getId() => 'admin'], $this->sitePermissionRoles([$user->getId()], $site->id()));
    }

    public function testRemovingMemberRevokesSitePermissionAndClearsDefaultItemSites(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite([$team->id()]);
        $user = $this->createUser();
        $this->addUserToTeam($user, $team, $this->createTeamRole(), true);
        $this->assertSame([$site->id()], $this->defaultItemSites($user->getId()));

        $this->submitTeamForm($team, [$site->id()], []);

        $this->assertSame([], $this->sitePermissionRoles([$user->getId()], $site->id()));
        $this->assertSame([], $this->defaultItemSites($user->getId()));
    }

    /**
     * Permissions on team sites come only from teams (ADR-020), so a site
     * that leaves its last team keeps no permissions, including the owner
     * permission core grants its creator.
     */
    public function testSiteLeavingItsLastTeamKeepsNoPermissions(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite([$team->id()]);
        $user = $this->createUser();
        $this->addUserToTeam($user, $team, $this->createTeamRole());

        $this->submitSiteForm($site, []);

        $this->assertSame(0, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM site_permission WHERE site_id = ?',
            [$site->id()]
        ));
    }

    public function testItemSitesOutsideTeamSitesAreLeftAlone(): void
    {
        $team = $this->createTeam();
        $teamSite = $this->createSite([$team->id()]);
        $otherSite = $this->createSite();
        $itemId = $this->api()->create('items', ['o:site' => [['o:id' => $otherSite->id()]]])->getContent()->id();

        $this->addResourceToTeams($itemId, [$team->id()]);

        $this->assertSame(1, $this->itemSiteCount([$itemId], $teamSite->id()));
        $this->assertSame(1, $this->itemSiteCount([$itemId], $otherSite->id()));
    }

    public function testRebuildRepairsDriftedCoreState(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite([$team->id()]);
        $itemId = $this->createItem([$team->id()])->id();
        $member = $this->createUser();
        $this->addUserToTeam($member, $team, $this->createTeamRole(), true);
        $outsider = $this->createUser();
        $this->connection()->executeStatement('DELETE FROM item_site WHERE item_id = ?', [$itemId]);
        $this->connection()->executeStatement('DELETE FROM site_permission WHERE site_id = ?', [$site->id()]);
        $this->connection()->executeStatement(
            "INSERT INTO site_permission (site_id, user_id, role) VALUES (?, ?, 'admin')",
            [$site->id(), $outsider->getId()]
        );
        $this->getServiceLocator()->get('Omeka\Settings\User')->set('default_item_sites', [], $member->getId());
        $this->clearEntityManager();

        $diff = $this->projection()->rebuild();
        $this->clearEntityManager();

        $this->assertSame(1, $this->itemSiteCount([$itemId], $site->id()));
        $this->assertSame(
            [$member->getId() => 'viewer'],
            $this->sitePermissionRoles([$member->getId(), $outsider->getId()], $site->id())
        );
        $this->assertSame([$site->id()], $this->defaultItemSites($member->getId()));
        $this->assertTrue($this->projection()->plan()->isEmpty());
        $this->assertSame(1, $diff->summary()['item_sites_added']);
    }

    public function testDeletingSiteRemovesItFromMembersDefaultItemSites(): void
    {
        $team = $this->createTeam();
        $keptSite = $this->createSite([$team->id()]);
        $deletedSite = $this->createSite([$team->id()]);
        $user = $this->createUser();
        $this->addUserToTeam($user, $team, $this->createTeamRole(), true);

        $this->api()->delete('sites', $deletedSite->id());

        $this->assertSame([$keptSite->id()], $this->defaultItemSites($user->getId()));
    }

    public function testEndOfRequestAppliesTeamLinksWrittenOutsideTheApi(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite([$team->id()]);
        $itemId = $this->createItem()->id();
        $this->clearEntityManager();
        $entityManager = $this->entityManager();
        $entityManager->persist(new TeamResource(
            $entityManager->find(Team::class, $team->id()),
            $entityManager->find(Item::class, $itemId)
        ));
        $entityManager->flush();
        $this->assertSame(0, $this->itemSiteCount([$itemId], $site->id()));

        $events = new EventManager($this->getServiceLocator()->get('SharedEventManager'), ['Laminas\Mvc\Application']);
        $events->trigger(MvcEvent::EVENT_FINISH);

        $this->assertSame(1, $this->itemSiteCount([$itemId], $site->id()));
        $this->assertFalse($this->projection()->hasPending());
    }

    public function testRemovingTeamSiteFromItemIsReverted(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite([$team->id()]);
        $itemId = $this->createItem([$team->id()])->id();
        $this->clearEntityManager();

        $this->api()->update('items', $itemId, ['o:site' => []], [], ['isPartial' => true]);

        $this->assertSame(1, $this->itemSiteCount([$itemId], $site->id()));
    }

    public function testAddingSiteToItemThatNoTeamOfItsGrantsIsReverted(): void
    {
        $team = $this->createTeam();
        $otherTeam = $this->createTeam();
        $otherTeamSite = $this->createSite([$otherTeam->id()]);
        $itemId = $this->createItem([$team->id()])->id();
        $this->clearEntityManager();

        $this->api()->update('items', $itemId, ['o:site' => [['o:id' => $otherTeamSite->id()]]], [], ['isPartial' => true]);

        $this->assertSame(0, $this->itemSiteCount([$itemId], $otherTeamSite->id()));
    }

    /**
     * Replacing a team's sites while adding an item set recursively updates
     * the child items' sites to the team's new sites only.
     */
    public function testTeamUpdateReplacingSitesAndAddingItemSetGivesItemsOnlyNewSites(): void
    {
        $team = $this->createTeam();
        $keptSite = $this->createSite([$team->id()]);
        $droppedSite = $this->createSite([$team->id()]);
        $itemSetId = $this->api()->create('item_sets', ['add_team' => []])->getContent()->id();
        $itemId = $this->api()->create('items', ['o:item_set' => [['o:id' => $itemSetId]]])->getContent()->id();
        $this->clearEntityManager();

        $this->api()->update('team', $team->id(), [
            'o:team_sites' => [$keptSite->id()],
            'o:item_sets' => [$itemSetId],
            'o:recursive_item_sets' => true,
        ], [], ['isPartial' => true]);
        $this->clearEntityManager();

        $this->assertSame(1, $this->itemSiteCount([$itemId], $keptSite->id()));
        $this->assertSame(0, $this->itemSiteCount([$itemId], $droppedSite->id()));
    }
}
