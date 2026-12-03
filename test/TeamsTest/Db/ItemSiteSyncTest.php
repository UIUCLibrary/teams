<?php
namespace TeamsTest\Db;

use Omeka\Api\Representation\SiteRepresentation;
use Teams\Api\Representation\TeamRepresentation;
use TeamsTest\DbTestCase;

/**
 * Items appear on (item_site) exactly the sites granted by their teams.
 *
 * Teams are linked to sites from either side: the site edit form
 * (Module::siteUpdate(), a 'team' key on a sites update) or the team edit
 * form (TeamAdapter::update(), an 'o:team_sites' key on a team update). Both
 * paths sync the item_site membership of every item belonging to the team.
 */
class ItemSiteSyncTest extends DbTestCase
{
    private const MANY_ITEMS = 20;

    public function testAddingTeamToSiteViaSiteFormAddsEveryTeamItemToSite(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite();
        $itemIds = $this->createItemIds(self::MANY_ITEMS, [$team->id()]);
        $this->clearEntityManager();
        $this->assertSame(0, $this->itemSiteCount($itemIds, $site->id()));

        $this->submitSiteForm($site, [$team->id()]);

        $this->assertSame(self::MANY_ITEMS, $this->itemSiteCount($itemIds, $site->id()));
    }

    /**
     * The sync flushes once for all of a team's items rather than once per
     * item, so its cost stays linear in the team's item count. Regression:
     * per-item flushes grew quadratically and exceeded PHP's execution time
     * limit for teams with a few hundred items.
     */
    public function testAddingTeamWithManyItemsToSiteViaSiteFormIsFast(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite();
        $this->createItemIds(self::MANY_ITEMS, [$team->id()]);
        $this->clearEntityManager();

        $start = microtime(true);
        $this->submitSiteForm($site, [$team->id()]);
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(15.0, $elapsed);
    }

    public function testRemovingTeamFromSiteViaSiteFormRemovesTeamItemsFromSite(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite();
        $itemIds = $this->createItemIds(self::MANY_ITEMS, [$team->id()]);
        $this->clearEntityManager();
        $this->submitSiteForm($site, [$team->id()]);

        $this->submitSiteForm($site, []);

        $this->assertSame(0, $this->itemSiteCount($itemIds, $site->id()));
    }

    public function testAddingSiteToTeamViaTeamFormAddsTeamItemToSite(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite();
        $item = $this->createItem([$team->id()]);
        $this->clearEntityManager();
        $this->assertSame(0, $this->itemSiteCount([$item->id()], $site->id()));

        $this->submitTeamForm($team, [$site->id()]);

        $this->assertSame(1, $this->itemSiteCount([$item->id()], $site->id()));
    }

    public function testRemovingSiteFromTeamViaTeamFormRemovesTeamItemFromSite(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite();
        $item = $this->createItem([$team->id()]);
        $this->clearEntityManager();
        $this->submitTeamForm($team, [$site->id()]);

        $this->submitTeamForm($team, []);

        $this->assertSame(0, $this->itemSiteCount([$item->id()], $site->id()));
    }

    public function testItemSharedByTwoTeamsJoinsSiteBothTeamsGrant(): void
    {
        [$teamF, $teamG, $site, $itemId] = $this->createSharedItemScenario();

        $this->submitTeamForm($teamF, [$site->id()]);
        $this->submitTeamForm($teamG, [$site->id()]);

        $this->assertSame(1, $this->itemSiteCount([$itemId], $site->id()));
    }

    /**
     * An item keeps a site membership while any of its teams still grants
     * that site.
     */
    public function testRemovingSiteFromOneOfTwoTeamsKeepsSharedItemOnSite(): void
    {
        [$teamF, $teamG, $site, $itemId] = $this->createSharedItemScenario();
        $this->submitTeamForm($teamF, [$site->id()]);
        $this->submitTeamForm($teamG, [$site->id()]);

        $this->submitTeamForm($teamF, []);

        $this->assertSame(1, $this->itemSiteCount([$itemId], $site->id()));
    }

    public function testRemovingSiteFromLastGrantingTeamViaSiteFormRemovesSharedItemFromSite(): void
    {
        [$teamF, $teamG, $site, $itemId] = $this->createSharedItemScenario();
        $this->submitTeamForm($teamF, [$site->id()]);
        $this->submitTeamForm($teamG, [$site->id()]);
        $this->submitTeamForm($teamF, []);

        $this->submitSiteForm($site, []);

        $this->assertSame(0, $this->itemSiteCount([$itemId], $site->id()));
    }

    /**
     * Regression: Module::filterByTeam() once read an undefined team id for a
     * site with no team, and count(null) threw a TypeError.
     */
    public function testBrowsingItemsOfSiteWithNoTeamReturnsResults(): void
    {
        $site = $this->createSite();

        $items = $this->api()->search('items', ['site_id' => $site->id()])->getContent();

        $this->assertIsArray($items);
    }

    /**
     * @param int $count
     * @param int[] $teamIds
     * @return int[]
     */
    private function createItemIds(int $count, array $teamIds): array
    {
        $itemIds = [];
        for ($i = 0; $i < $count; $i++) {
            $itemIds[] = $this->createItem($teamIds)->id();
        }
        return $itemIds;
    }

    /**
     * Creates two teams sharing one item, and a site neither team grants yet.
     *
     * @return array{0: TeamRepresentation, 1: TeamRepresentation, 2: SiteRepresentation, 3: int}
     */
    private function createSharedItemScenario(): array
    {
        $teamF = $this->createTeam();
        $teamG = $this->createTeam();
        $site = $this->createSite();
        $item = $this->createItem([$teamF->id(), $teamG->id()]);
        $this->clearEntityManager();
        return [$teamF, $teamG, $site, $item->id()];
    }
}
