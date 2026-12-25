<?php
namespace TeamsTest\Db;

use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Entity\User;
use Teams\Api\Representation\TeamRepresentation;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Pins the current behaviour of the "bypass team filter" feature.
 *
 * The global setting teams_filter_bypass_roles lists the core roles allowed
 * to pass bypass_team_filter in a search and see every team's resources.
 * Each test builds two teams with one item each, makes the user a current
 * member of team A, and asserts the exact set of items an API search returns.
 */
class VisibilityBypassTest extends DbTestCase
{
    /**
     * Builds team A (with item A) and team B (with item B) as the admin.
     *
     * @return array{TeamRepresentation, ItemRepresentation, ItemRepresentation}
     */
    private function createTwoTeamItems(): array
    {
        $teamA = $this->createTeam();
        return [
            $teamA,
            $this->createItem([$teamA->id()]),
            $this->createItem([$this->createTeam()->id()]),
        ];
    }

    /**
     * Makes the user a current member of team A, then searches items as them.
     *
     * @param User $user Becomes the authenticated identity for the search.
     * @param TeamRepresentation $teamA The user's current team.
     * @param array $query Search params, e.g. bypass_team_filter.
     * @return int[] Ids of the returned items, sorted ascending.
     */
    private function searchItemsAs(User $user, TeamRepresentation $teamA, array $query): array
    {
        $this->addUserToTeam($user, $teamA, $this->createTeamRole(TeamRolePermissions::ALL), true);
        $this->login($user);
        $this->clearEntityManager();

        $ids = array_map(
            static fn (ItemRepresentation $item): int => $item->id(),
            $this->api()->search('items', $query)->getContent()
        );
        sort($ids);
        return $ids;
    }

    /**
     * Sets the teams_filter_bypass_roles global setting.
     *
     * @param mixed $value Anything the module config form could have stored.
     */
    private function setBypassRoles($value): void
    {
        $this->getServiceLocator()->get('Omeka\Settings')
            ->set('teams_filter_bypass_roles', $value);
    }

    public function testGlobalAdminWithBypassFlagSeesEveryTeamItem(): void
    {
        [$teamA, $itemA, $itemB] = $this->createTwoTeamItems();
        $user = $this->createUser('global_admin');

        $ids = $this->searchItemsAs($user, $teamA, ['bypass_team_filter' => 1]);

        $this->assertSame([$itemA->id(), $itemB->id()], $ids);
    }

    public function testGlobalAdminWithoutBypassFlagSeesOnlyCurrentTeamItems(): void
    {
        [$teamA, $itemA] = $this->createTwoTeamItems();
        $user = $this->createUser('global_admin');

        $ids = $this->searchItemsAs($user, $teamA, []);

        $this->assertSame([$itemA->id()], $ids);
    }

    public function testEditorWithBypassFlagAndDefaultSettingsSeesOnlyCurrentTeamItems(): void
    {
        [$teamA, $itemA] = $this->createTwoTeamItems();
        $user = $this->createUser('editor');

        $ids = $this->searchItemsAs($user, $teamA, ['bypass_team_filter' => 1]);

        $this->assertSame([$itemA->id()], $ids);
    }

    /**
     * Known bug: when the setting is stored as an array (as the config form
     * saves it) the code discards it and uses ['global_admin'], so no role
     * configured by an admin can ever bypass the team filter.
     */
    public function testKnownBugEditorListedInSettingArrayStillSeesOnlyCurrentTeamItems(): void
    {
        [$teamA, $itemA] = $this->createTwoTeamItems();
        $this->setBypassRoles(['global_admin', 'editor']);
        $user = $this->createUser('editor');

        $ids = $this->searchItemsAs($user, $teamA, ['bypass_team_filter' => 1]);

        $this->assertSame([$itemA->id()], $ids);
    }

    /**
     * Known bug: when the setting is stored as a bare string, Module::filterByTeam
     * appends it to itself with [], which PHP 8 forbids for strings, so the
     * search dies with an Error instead of returning items.
     */
    public function testKnownBugSingleStringSettingThrowsErrorOnSearch(): void
    {
        [$teamA, $itemA, $itemB] = $this->createTwoTeamItems();
        $this->setBypassRoles('editor');
        $user = $this->createUser('editor');
        $this->addUserToTeam($user, $teamA, $this->createTeamRole(TeamRolePermissions::ALL), true);
        $this->login($user);
        $this->clearEntityManager();

        $this->expectException(\Error::class);
        $this->expectExceptionMessage('[] operator not supported for strings');

        $this->api()->search('items', ['bypass_team_filter' => 1]);
    }
}
