<?php
namespace TeamsTest\Db;

use Omeka\Entity\User;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Characterisation of the "bypass team filter" feature: a user whose
 * core role is in the `teams_filter_bypass_roles` setting may pass
 * `bypass_team_filter => 1` in a search and see every team's resources
 * instead of only their current team's.
 *
 * The tests pin the current behaviour of Module::filterByTeam() against
 * the documented contract. Any observable divergence is a known bug and
 * is pinned by a `testKnownBug*` method instead of being fixed.
 */
class VisibilityBypassTest extends DbTestCase
{
    /**
     * Creates team A and team B with one item each, plus a user who is the
     * current member of team A.
     *
     * Returns a [teamA, teamB, itemAId, itemBId, user] tuple.
     *
     * @param string $coreRole Core Omeka role for the user.
     * @return array{0: \Teams\Api\Representation\TeamRepresentation, 1: \Teams\Api\Representation\TeamRepresentation, 2: int, 3: int, 4: User}
     */
    private function makeFixture(string $coreRole): array
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $itemA = $this->createItem([$teamA->id()]);
        $itemB = $this->createItem([$teamB->id()]);
        $user = $this->createUser($coreRole);
        $this->addUserToTeam($user, $teamA, $this->createTeamRole(TeamRolePermissions::ALL), true);

        return [$teamA, $teamB, $itemA->id(), $itemB->id(), $user];
    }

    /**
     * Logs in as the given user, clears the entity manager, and returns the
     * sorted ids of the items returned by an items search with the given
     * params.
     *
     * @param User $user
     * @param array<string, mixed> $params
     * @return int[]
     */
    private function searchItemIds(User $user, array $params): array
    {
        $this->login($user);
        $this->clearEntityManager();

        $results = $this->api()->search('items', $params)->getContent();
        $ids = [];
        foreach ($results as $item) {
            $ids[] = $item->id();
        }
        sort($ids);

        return $ids;
    }

    /**
     * A global admin who passes the flag sees both teams' items.
     */
    public function testGlobalAdminWithBypassFlagSeesBothTeamsItems(): void
    {
        [, , $itemAId, $itemBId, $user] = $this->makeFixture('global_admin');

        $this->assertSame([$itemAId, $itemBId], $this->searchItemIds($user, ['bypass_team_filter' => 1]));
    }

    /**
     * A global admin who does not pass the flag sees only their current team's items.
     */
    public function testGlobalAdminWithoutBypassFlagSeesOnlyCurrentTeamItems(): void
    {
        [, , $itemAId, $itemBId, $user] = $this->makeFixture('global_admin');

        $this->assertSame([$itemAId], $this->searchItemIds($user, []));
    }

    /**
     * An editor who passes the flag, with default settings, sees only their current team's items.
     */
    public function testEditorWithBypassFlagAndDefaultSettingsSeesOnlyCurrentTeamItems(): void
    {
        [, , $itemAId, $itemBId, $user] = $this->makeFixture('editor');

        $this->assertSame([$itemAId], $this->searchItemIds($user, ['bypass_team_filter' => 1]));
    }

    /**
     * Known bug: with an array-valued `teams_filter_bypass_roles`,
     * Module::filterByTeam() resets the value to ['global_admin'] instead of
     * keeping the configured roles, so a configured non-admin role (here
     * 'editor') cannot bypass the filter even with the flag set.
     *
     * @see Module.php:739-743
     */
    public function testKnownBugEditorBypassIsDroppedWhenBypassRolesIsAnArray(): void
    {
        [, , $itemAId, $itemBId, $user] = $this->makeFixture('editor');
        $this->getServiceLocator()->get('Omeka\Settings')->set('teams_filter_bypass_roles', ['global_admin', 'editor']);

        $this->assertSame([$itemAId], $this->searchItemIds($user, ['bypass_team_filter' => 1]));
    }

    /**
     * Known bug: when the setting is stored as a single string (rather than
     * an array), the bypass code tries to append the string to itself with
     * `$roles[] = $roles`, which throws \Error before any filter decision is
     * made.
     *
     * @see Module.php:739-740
     */
    public function testKnownBugStringBypassRoleSettingThrows(): void
    {
        [, , , , $user] = $this->makeFixture('editor');
        $this->getServiceLocator()->get('Omeka\Settings')->set('teams_filter_bypass_roles', 'editor');
        $this->login($user);
        $this->clearEntityManager();

        $this->expectException(\Error::class);
        $this->expectExceptionMessage('[] operator not supported for strings');

        $this->api()->search('items', ['bypass_team_filter' => 1])->getContent();
    }
}
