<?php
namespace TeamsTest\Db;

use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Characterisation of the "bypass team filter" feature for API item searches.
 *
 * The product description: `teams_filter_bypass_roles` holds the core roles
 * allowed to bypass team filtering (default `['global_admin']`), and a user
 * with one of those roles who passes `bypass_team_filter => 1` in a search
 * sees every team's items instead of only their current team's.
 *
 * Each test creates items in two teams, logs in as a current member of team
 * A, and asserts the exact set of item ids the search returns.
 */
class VisibilityBypassTest extends DbTestCase
{
    /**
     * Creates team A with an item, team B with an item, and a user with the
     * given core role who is a current member of team A.
     *
     * @param string $coreRole Core Omeka role of the user.
     * @param array|string|null $bypassRoles Value stored in
     *     `teams_filter_bypass_roles`; for an editor test, pass the setting
     *     to write, or ['global_admin'] is written so the test does not
     *     depend on the default. A global_admin test keeps the default
     *     unless a setting is given.
     * @return int[] Item ids of the user and of the other team's item.
     */
    private function setUpTwoTeams(string $coreRole, $bypassRoles = null): array
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $itemA = $this->createItem([$teamA->id()]);
        $itemB = $this->createItem([$teamB->id()]);
        $user = $this->createUser($coreRole);
        $this->addUserToTeam($user, $teamA, $this->createTeamRole(TeamRolePermissions::NONE), true);
        if ($bypassRoles !== null || $coreRole !== 'global_admin') {
            $this->getServiceLocator()->get('Omeka\Settings')
                ->set('teams_filter_bypass_roles', $bypassRoles ?? ['global_admin']);
        }
        $this->login($user);
        $this->clearEntityManager();
        return [$itemA->id(), $itemB->id()];
    }

    /**
     * Searches items as the logged-in user and returns the ids, sorted.
     *
     * @param array $query
     * @return int[]
     */
    private function searchItemIds(array $query): array
    {
        $ids = array_map(
            fn ($item) => $item->id(),
            $this->api()->search('items', $query)->getContent()
        );
        sort($ids);
        return $ids;
    }

    public function testGlobalAdminPassingTheFlagSeesBothTeamsItems(): void
    {
        [$itemA, $itemB] = $this->setUpTwoTeams('global_admin', ['global_admin']);

        $this->assertSame(
            [$itemA, $itemB],
            $this->searchItemIds(['bypass_team_filter' => 1])
        );
    }

    public function testGlobalAdminWithoutTheFlagSeesOnlyTheirCurrentTeamsItems(): void
    {
        [$itemA] = $this->setUpTwoTeams('global_admin', ['global_admin']);

        $this->assertSame([$itemA], $this->searchItemIds([]));
    }

    public function testEditorPassingTheFlagWithDefaultSettingsSeesOnlyTheirCurrentTeamsItems(): void
    {
        [$itemA] = $this->setUpTwoTeams('editor');

        $this->assertSame(
            [$itemA],
            $this->searchItemIds(['bypass_team_filter' => 1])
        );
    }

    /**
     * Known bug: a bypass role list other than the default is ignored because
     * filterByTeam() replaces any array setting with ['global_admin'].
     */
    public function testKnownBugNonDefaultRoleListIsIgnored(): void
    {
        [$itemA] = $this->setUpTwoTeams('editor', ['global_admin', 'editor']);

        $this->assertSame(
            [$itemA],
            $this->searchItemIds(['bypass_team_filter' => 1])
        );
    }

    /**
     * Known bug: a setting stored as a single role string throws instead of
     * being treated as a one-role list.
     */
    public function testKnownBugSingleRoleStringSettingThrows(): void
    {
        [$itemA] = $this->setUpTwoTeams('editor', 'editor');

        $this->expectException(\Error::class);
        $this->expectExceptionMessage('[] operator not supported for strings');

        $this->searchItemIds(['bypass_team_filter' => 1]);
    }
}
