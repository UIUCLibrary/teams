<?php

namespace TeamsTest\Db;

use Omeka\Api\Exception\BadRequestException;
use Omeka\Api\Exception\PermissionDeniedException;
use Omeka\Entity\ItemSet;
use Omeka\Entity\Site;
use Omeka\Entity\SiteItemSet;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Pins how the team search filter chooses the team context to filter by.
 *
 * Module::filterByTeam() and Module::getTeamContext() decide which teams a
 * search is scoped to: the user's current team, an explicit team_id, every
 * team the user belongs to (all_user_teams), the teams of a site_id, or the
 * orphan (teamless) mode of getOrphans(). Each test drives a search through
 * the API and asserts the exact set of ids returned. Current-team filtering
 * of the plain search, per-resource-type joins and the bypass settings are
 * pinned by VisibilityItemsTest, VisibilityResourceTypesTest and
 * VisibilityBypassTest; this class covers only the context selection.
 */
class VisibilityContextTest extends DbTestCase
{
    /**
     * Searches a resource as the current identity and returns the ids found.
     *
     * @param string $resource API resource, e.g. 'items'.
     * @param array $query Search params.
     * @return int[] Ids of the returned records, sorted ascending.
     */
    private function searchIds(string $resource, array $query = []): array
    {
        $this->clearEntityManager();
        $ids = array_map(
            static fn ($record): int => $record->id(),
            $this->api()->search($resource, $query)->getContent()
        );
        sort($ids);
        return $ids;
    }

    /**
     * Creates an item, optionally in teams, with the given visibility.
     *
     * @param int[] $teamIds
     * @param bool $isPublic
     * @return int The item id.
     */
    private function createTeamItem(array $teamIds, bool $isPublic = true): int
    {
        $item = $this->api()->create('items', ['o:is_public' => $isPublic])->getContent();
        $this->addResourceToTeams($item->id(), $teamIds);
        return $item->id();
    }

    /**
     * Adds a user to a team as a current member with every team permission.
     *
     * @param \Omeka\Entity\User $user
     * @param \Teams\Api\Representation\TeamRepresentation $team
     */
    private function joinCurrentTeam($user, $team): void
    {
        $this->addUserToTeam($user, $team, $this->createTeamRole(TeamRolePermissions::ALL), true);
    }

    /**
     * Links an item set to a site, as the site's item set browse does.
     *
     * The core item set adapter restricts site_id searches to linked sets;
     * Teams must not further filter them by team.
     *
     * @param int $itemSetId
     * @param int $siteId
     * @param int $position
     */
    private function linkItemSetToSite(int $itemSetId, int $siteId, int $position): void
    {
        $entityManager = $this->entityManager();
        $site = $entityManager->find(Site::class, $siteId);
        $itemSet = $entityManager->find(ItemSet::class, $itemSetId);
        if (!$site instanceof Site || !$itemSet instanceof ItemSet) {
            throw new \RuntimeException('Fixture site or item set not found.');
        }
        $link = new SiteItemSet();
        $link->setSite($site);
        $link->setItemSet($itemSet);
        $link->setPosition($position);
        $entityManager->persist($link);
        $entityManager->flush();
    }

    /**
     * Counts team_user rows of a user, optionally only the ranked ones.
     *
     * @param int $userId
     * @param bool $currentOnly
     * @return int
     */
    private function countTeamUsers(int $userId, bool $currentOnly = false): int
    {
        $sql = 'SELECT COUNT(*) FROM team_user WHERE user_id = ?';
        if ($currentOnly) {
            $sql .= ' AND current_rank > 0';
        }
        return (int) $this->connection()->fetchOne($sql, [$userId]);
    }

    public function testItemSearchByUserWithoutTeamMembershipReturnsEveryItem(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $itemA = $this->createTeamItem([$teamA->id()]);
        $itemB = $this->createTeamItem([$teamB->id()]);
        $itemNone = $this->createTeamItem([]);
        $user = $this->createUser('editor');
        $this->login($user);

        $ids = $this->searchIds('items');

        // getTeamContext() yields the [0] sentinel, and filterByTeam()
        // returns before adding any join, so the search is unfiltered.
        $this->assertSame([$itemA, $itemB, $itemNone], $ids);
    }

    /**
     * A search by a member whose memberships are all unranked filters by
     * their first (lowest-id) membership - the team joined first - without
     * writing: reads never write a rank (ADR-018).
     */
    public function testSearchWithNoCurrentTeamFiltersByFirstJoinedTeamWithoutWriting(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $itemA = $this->createTeamItem([$teamA->id()]);
        $this->createTeamItem([$teamB->id()]);
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $user = $this->createUser('editor');
        $this->addUserToTeam($user, $teamA, $role);
        $this->addUserToTeam($user, $teamB, $role);
        $this->login($user);

        $this->assertSame(0, $this->countTeamUsers($user->getId(), true));

        $ids = $this->searchIds('items');

        // The first membership scopes the filter, and the read leaves no
        // rank marking behind.
        $this->assertSame([$itemA], $ids);
        $this->assertSame(0, $this->countTeamUsers($user->getId(), true));
    }

    public function testTeamIdSearchOverridesTheCurrentTeam(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $this->createTeamItem([$teamA->id()]);
        $itemB = $this->createTeamItem([$teamB->id()]);
        $this->createTeamItem([]);
        $user = $this->createUser('editor');
        $this->joinCurrentTeam($user, $teamA);
        $this->login($user);

        $ids = $this->searchIds('items', ['team_id' => [$teamB->id()]]);

        $this->assertSame([$itemB], $ids);
    }

    /**
     * Known bug: with a scalar team_id, getTeamContext() normalizes it into
     * a local $team_id but then loops over $query['team_id'] itself, so
     * foreach() runs on an int and raises a warning (which PHPUnit surfaces
     * as an exception here).
     */
    public function testKnownBugScalarTeamIdSearchTriggersForeachWarning(): void
    {
        $team = $this->createTeam();
        $this->createTeamItem([$team->id()]);

        try {
            $this->searchIds('items', ['team_id' => $team->id()]);
        } catch (\Throwable $e) {
            $this->assertStringContainsString('foreach() argument must be of type array|object', $e->getMessage());
            return;
        }
        $this->fail('Expected the scalar team_id foreach warning.');
    }

    public function testTeamIdSearchRejectsNonIntegerTeamIds(): void
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('team id has to be an integer');

        $this->searchIds('items', ['team_id' => ['3']]);
    }

    public function testAllUserTeamsSearchReturnsItemsOfEveryMembership(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $itemA = $this->createTeamItem([$teamA->id()]);
        $itemB = $this->createTeamItem([$teamB->id()]);
        $itemNone = $this->createTeamItem([]);
        $user = $this->createUser('global_admin');
        $this->joinCurrentTeam($user, $teamA);
        $this->addUserToTeam($user, $teamB, $this->createTeamRole(TeamRolePermissions::ALL));
        $this->login($user);

        $ids = $this->searchIds('items', ['all_user_teams' => 1]);

        $this->assertSame([$itemA, $itemB], $ids);
        $this->assertNotContains($itemNone, $ids);
    }

    /**
     * The all_user_teams context resolves memberships with an API search on
     * the team-user resource, which only users allowed to search it (by
     * practice global admins) may do: for an editor the item search dies
     * with PermissionDeniedException.
     */
    public function testAllUserTeamsSearchDeniedForEditors(): void
    {
        $teamA = $this->createTeam();
        $user = $this->createUser('editor');
        $this->joinCurrentTeam($user, $teamA);
        $this->login($user);

        $this->expectException(PermissionDeniedException::class);

        $this->searchIds('items', ['all_user_teams' => 1]);
    }

    public function testAllUserTeamsSearchKeepsOtherSearchCriteria(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $itemAPublic = $this->createTeamItem([$teamA->id()]);
        $itemAPrivate = $this->createTeamItem([$teamA->id()], false);
        $itemBPublic = $this->createTeamItem([$teamB->id()]);
        $itemBPrivate = $this->createTeamItem([$teamB->id()], false);
        $itemNonePublic = $this->createTeamItem([]);
        $user = $this->createUser('global_admin');
        $this->joinCurrentTeam($user, $teamA);
        $this->addUserToTeam($user, $teamB, $this->createTeamRole(TeamRolePermissions::ALL));
        $this->login($user);

        $ids = $this->searchIds('items', ['all_user_teams' => 1, 'is_public' => 0]);

        $this->assertSame([$itemAPrivate, $itemBPrivate], $ids);
        $this->assertNotContains($itemAPublic, $ids);
        $this->assertNotContains($itemBPublic, $ids);
        $this->assertNotContains($itemNonePublic, $ids);
    }

    public function testSiteIdSearchOnMultiTeamSiteKeepsOtherSearchCriteria(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $site = $this->createSite([$teamA->id(), $teamB->id()]);
        $itemAPublic = $this->createTeamItem([$teamA->id()]);
        $itemAPrivate = $this->createTeamItem([$teamA->id()], false);
        $itemBPublic = $this->createTeamItem([$teamB->id()]);
        $itemBPrivate = $this->createTeamItem([$teamB->id()], false);
        $user = $this->createUser('global_admin');
        $this->login($user);

        $ids = $this->searchIds('items', ['site_id' => $site->id(), 'is_public' => 0]);

        $this->assertSame([$itemAPrivate, $itemBPrivate], $ids);
        $this->assertNotContains($itemAPublic, $ids);
        $this->assertNotContains($itemBPublic, $ids);
    }

    public function testSiteIdSearchRestrictsItemsToTheSitesTeam(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $siteA = $this->createSite([$teamA->id()]);
        $siteB = $this->createSite([$teamB->id()]);
        $itemA = $this->createTeamItem([$teamA->id()]);
        $itemB = $this->createTeamItem([$teamB->id()]);
        $this->createTeamItem([]);

        $idsForA = $this->searchIds('items', ['site_id' => $siteA->id()]);
        $idsForB = $this->searchIds('items', ['site_id' => $siteB->id()]);

        $this->assertSame([$itemA], $idsForA);
        $this->assertSame([$itemB], $idsForB);
    }

    public function testItemSetSearchWithSiteIdIgnoresTheTeamFilter(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $siteA = $this->createSite([$teamA->id()]);
        $setA = $this->api()->create('item_sets', [
            'o:is_public' => true,
            'add_team' => [$teamA->id()],
        ])->getContent()->id();
        $setB = $this->api()->create('item_sets', [
            'o:is_public' => true,
            'add_team' => [$teamB->id()],
        ])->getContent()->id();
        // Unlinked and linked to the site: the core adapter keeps unlinked
        // sets out, Teams must not additionally filter by team.
        $this->api()->create('item_sets', [
            'o:is_public' => true,
            'add_team' => [$teamA->id()],
        ]);
        $this->linkItemSetToSite($setA, $siteA->id(), 1);
        $this->linkItemSetToSite($setB, $siteA->id(), 2);

        $ids = $this->searchIds('item_sets', ['site_id' => $siteA->id()]);

        $this->assertSame([$setA, $setB], $ids);
    }

    public function testSiteIdSearchOnSiteWithoutTeamReturnsNoItems(): void
    {
        $teamA = $this->createTeam();
        $this->createTeamItem([$teamA->id()]);
        $siteNoTeam = $this->createSite([]);

        $ids = $this->searchIds('items', ['site_id' => $siteNoTeam->id()]);

        // The site's missing teams become the [0] deny sentinel here, unlike
        // the [0] no-filter path for a user without memberships.
        $this->assertSame([], $ids);
    }

    public function testOrphansSearchReturnsOnlyItemsWithNoTeam(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $this->createTeamItem([$teamA->id()]);
        $this->createTeamItem([$teamB->id()]);
        $itemNoneA = $this->createTeamItem([]);
        $itemNoneB = $this->createTeamItem([]);

        $ids = $this->searchIds('items', ['orphans' => 1]);

        $this->assertSame([$itemNoneA, $itemNoneB], $ids);
    }

    public function testLoggedOutItemSearchIsNotTeamFiltered(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $itemA = $this->createTeamItem([$teamA->id()]);
        $itemB = $this->createTeamItem([$teamB->id()]);
        $itemNone = $this->createTeamItem([]);
        $this->logout();

        $ids = $this->searchIds('items');

        // filterByTeam() returns before any filtering when there is no
        // identity.
        $this->assertSame([$itemA, $itemB, $itemNone], $ids);
    }
}
