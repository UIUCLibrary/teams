<?php

declare(strict_types=1);

namespace TeamsTest\Db;

use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Entity\User;
use Teams\Api\Representation\TeamRepresentation;
use Teams\Api\Representation\TeamRoleRepresentation;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Pins the current behaviour of the `bypass_team_filter` search parameter.
 *
 * The module reads `teams_filter_bypass_roles` from the global settings and
 * allows users whose core role is in that list to pass
 * `bypass_team_filter => 1` in an API search to see resources outside their
 * current team.
 *
 * The code as of this writing has two defects documented by tests 4 and 5:
 * when the setting is stored as a plain array the role list is replaced with
 * `['global_admin']` (Module.php:748), and when it is stored as a string the
 * `$bypassTeamsRilterRoles[] = ...` idiom throws a PHP \Error (Module.php:740)
 * because PHP 8 does not support appending to a string.
 */
class VisibilityBypassTest extends DbTestCase
{
    private User $admin;

    private User $editor;

    private TeamRoleRepresentation $viewerRole;

    private TeamRepresentation $teamA;

    private TeamRepresentation $teamB;

    private ItemRepresentation $itemA;

    private ItemRepresentation $itemB;

    private function globalAdminRole(): string
    {
        return 'global_admin';
    }

    private function editorRole(): string
    {
        return 'editor';
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->viewerRole = $this->createTeamRole(TeamRolePermissions::NONE);
        $this->teamA = $this->createTeam('team-a');
        $this->teamB = $this->createTeam('team-b');
        $this->admin = $this->createUser($this->globalAdminRole(), 'bypass-admin');
        $this->editor = $this->createUser($this->editorRole(), 'bypass-editor');
        $this->addUserToTeam($this->admin, $this->teamA, $this->viewerRole, true);
        $this->addUserToTeam($this->editor, $this->teamA, $this->viewerRole, true);
        $this->itemA = $this->createItem([$this->teamA->id()]);
        $this->itemB = $this->createItem([$this->teamB->id()]);
        $this->clearEntityManager();
    }

    private function searchItemIds(array $params = []): array
    {
        $this->login($this->currentUser());
        $this->clearEntityManager();
        $items = $this->api()->search('items', $params)->getContent();
        $this->clearEntityManager();
        return array_map(fn (ItemRepresentation $item) => $item->id(), $items);
    }

    private function settingsKey(): string
    {
        return 'teams_filter_bypass_roles';
    }

    private function setBypassRoles($roles): void
    {
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $settings->set($this->settingsKey(), $roles);
        // Reset the in-memory cache so the next read hits the database.
        $cacheProperty = new \ReflectionProperty(
            \Omeka\Settings\AbstractSettings::class,
            'cache'
        );
        $cacheProperty->setAccessible(true);
        $cacheProperty->setValue($settings, null);
    }

    private function itemIdsOf(ItemRepresentation ...$items): array
    {
        return array_map(fn (ItemRepresentation $item) => $item->id(), $items);
    }

    /**
     * A global admin passing `bypass_team_filter` sees resources from all
     * teams, not just their current one.
     */
    public function testGlobalAdminWithBypassFlagSeesAllItems(): void
    {
        $this->login($this->admin);
        $this->clearEntityManager();

        $ids = $this->searchItemIds(['bypass_team_filter' => 1]);

        $this->assertSame(
            $this->itemIdsOf($this->itemA, $this->itemB),
            $ids
        );
    }

    /**
     * A global admin without the flag sees only their current team's items.
     */
    public function testGlobalAdminWithoutBypassFlagSeesOnlyCurrentTeamItems(): void
    {
        $this->login($this->admin);
        $this->clearEntityManager();

        $ids = $this->searchItemIds([]);

        $this->assertSame(
            $this->itemIdsOf($this->itemA),
            $ids
        );
    }

    /**
     * An editor passing `bypass_team_filter` with the default role list
     * (only `global_admin`) sees only their current team's items.
     */
    public function testEditorWithBypassFlagDefaultRolesSeesOnlyCurrentTeamItems(): void
    {
        $this->login($this->editor);
        $this->clearEntityManager();

        $ids = $this->searchItemIds(['bypass_team_filter' => 1]);

        $this->assertSame(
            $this->itemIdsOf($this->itemA),
            $ids
        );
    }

    /**
     * Known bug: when the bypass role list is stored as a plain array the
     * code replaces it with `['global_admin']` regardless of the stored value,
     * so editors listed in the setting still cannot bypass the filter.
     *
     * Module.php:741-743:
     *     } else {
     *         $bypassTeamsRilterRoles = ['global_admin'];
     *     }
     *
     * Suggested fix: drop the else branch so the list stays as the user
     * saved it.
     */
    public function testKnownBugEditorListedInBypassRolesArrayIsIgnored(): void
    {
        $this->setBypassRoles([$this->globalAdminRole(), $this->editorRole()]);
        $this->login($this->editor);
        $this->clearEntityManager();

        $ids = $this->searchItemIds(['bypass_team_filter' => 1]);

        $this->assertSame(
            $this->itemIdsOf($this->itemA),
            $ids
        );
    }

    /**
     * Known bug: when the bypass role list is stored as a string the module
     * throws a PHP \Error on search, because `$str[] = $str` is not legal in
     * PHP 8. The search therefore never completes; the caller receives no
     * items and the error surfaces on the next request.
     *
     * Module.php:740:
     *     $bypassTeamsRilterRoles[] = $bypassTeamsRilterRoles;
     *
     * Suggested fix: replace the append idiom with
     * `$bypassTeamsRilterRoles = [$bypassTeamsRilterRoles];`.
     */
    public function testKnownBugStringSettingThrowsErrorOnBypassSearch(): void
    {
        $this->setBypassRoles('editor');
        $this->login($this->editor);
        $this->clearEntityManager();

        $this->expectException(\Error::class);
        $this->searchItemIds(['bypass_team_filter' => 1]);
    }
}
