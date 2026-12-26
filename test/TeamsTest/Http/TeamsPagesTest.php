<?php
namespace TeamsTest\Http;

use Omeka\Mvc\Exception\PermissionDeniedException;
use Teams\Api\Representation\TeamRepresentation;
use Teams\Api\Representation\TeamRoleRepresentation;
use TeamsTest\HttpControllerTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Pins the routing-level behaviour of every Teams admin route: which page
 * renders for the global admin, and which actions Omeka's dispatch-time
 * ACL turns an editor team member away from. Complements
 * ResourcePagesUiTest and BrowseAndSearchUiTest, which pin the Teams UI
 * injected into core Omeka pages.
 *
 * The core ACL rules registered by AclRuleManager let every role reach the
 * index, teamDetail and currentTeam actions of the Index controller; all
 * other Teams routes are global_admin-only, and the ACL denial surfaces
 * from dispatch as an exception (the app would render it as a 403).
 */
class TeamsPagesTest extends HttpControllerTestCase
{
    // Teams pages as the global admin //

    public function testTeamBrowsePageShowsCurrentTeamAndTeams(): void
    {
        $team = $this->createTeam();
        $this->addUserToTeam($this->currentUser(), $team, $this->createTeamRole(TeamRolePermissions::ALL), true);

        $this->dispatch('/admin/teams');

        $this->assertResponseStatusCode(200);
        $this->assertQueryContentRegex('h2', '/Current Team: ' . preg_quote($team->name(), '/') . '/');
    }

    public function testTeamDetailPageShowsTeamMetadata(): void
    {
        $team = $this->createTeam();

        $this->dispatch('/admin/teams/' . $team->id());

        $this->assertResponseStatusCode(200);
        $this->assertQuery('#item-metadata');
        $this->assertQueryContentRegex('#item-metadata', '/' . preg_quote($team->name(), '/') . '/');
    }

    public function testTeamUpdatePageShowsEditForm(): void
    {
        $team = $this->createTeam();

        $this->dispatch('/admin/teams/' . $team->id() . '/update');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('form#team-update-form');
    }

    public function testTeamAddPageShowsForm(): void
    {
        $this->dispatch('/admin/teams/add');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('form');
    }

    public function testTeamDeletePageShowsConfirmation(): void
    {
        $team = $this->createTeam();

        $this->dispatch('/admin/teams/' . $team->id() . '/delete');

        $this->assertResponseStatusCode(200);
        $this->assertQueryContentRegex('h1', '/Delete Team/');
    }

    public function testRoleBrowsePageListsRoles(): void
    {
        $role = $this->createTeamRole(TeamRolePermissions::ALL);

        $this->dispatch('/admin/teams/roles');

        $this->assertResponseStatusCode(200);
        $this->assertQueryContentRegex('body', '/' . preg_quote($role->name(), '/') . '/');
    }

    public function testRoleDetailPageShowsRoleMetadata(): void
    {
        $role = $this->createTeamRole(TeamRolePermissions::NONE);

        $this->dispatch('/admin/teams/roles/' . $role->id());

        $this->assertResponseStatusCode(200);
        $this->assertQuery('#item-metadata');
        $this->assertQueryContentRegex('#item-metadata', '/' . preg_quote($role->name(), '/') . '/');
    }

    public function testNestedRolesRouteShowsRoleBrowse(): void
    {
        // The config nests a second "roles" child under admin/teams/roles,
        // so /admin/teams/roles/roles also lands on the role browse page.
        $role = $this->createTeamRole(TeamRolePermissions::NONE);

        $this->dispatch('/admin/teams/roles/roles');

        $this->assertResponseStatusCode(200);
        $this->assertQueryContentRegex('body', '/' . preg_quote($role->name(), '/') . '/');
    }

    public function testRoleAddPageShowsForm(): void
    {
        $this->dispatch('/admin/teams/roles/add');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('form');
    }

    public function testUnusedRoleDeletePageAsksConfirmation(): void
    {
        $role = $this->createTeamRole(TeamRolePermissions::NONE);

        $this->dispatch('/admin/teams/roles/' . $role->id() . '/delete');

        $this->assertResponseStatusCode(200);
        $this->assertQueryContentRegex('body', '/Are you sure you want to delete this role/');
    }

    public function testUsedRoleDeletePageReportsItsUsers(): void
    {
        $team = $this->createTeam();
        $role = $this->createTeamRole(TeamRolePermissions::NONE);
        $user = $this->createUser('editor');
        $this->addUserToTeam($user, $team, $role);

        $this->dispatch('/admin/teams/roles/' . $role->id() . '/delete');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('#page-actions');
        $this->assertQueryContentRegex('#page-actions', '/Return to Roles/');
        $this->assertQueryContentRegex('body', '/being used by the following teams/');
    }

    /**
     * Known bug: the admin/teams/roles/:id/update route dispatches
     * Update::roleUpdate, which the Update controller does not define, so
     * the route resolves to a 404 for everyone.
     */
    public function testKnownBugRoleUpdateRouteHasNoAction(): void
    {
        $role = $this->createTeamRole(TeamRolePermissions::NONE);

        $this->dispatch('/admin/teams/roles/' . $role->id() . '/update');

        $this->assertResponseStatusCode(404);
    }

    public function testAllTeamsPageListsEveryTeam(): void
    {
        $first = $this->createTeam();
        $second = $this->createTeam();

        $this->dispatch('/admin/teams/all');

        $this->assertResponseStatusCode(200);
        $this->assertQueryContentRegex('body', '/' . preg_quote($first->name(), '/') . '/');
        $this->assertQueryContentRegex('body', '/' . preg_quote($second->name(), '/') . '/');
    }

    /**
     * Known bug: currentTeamAction only returns from its POST branch, so a
     * GET to the change-current-team route renders a missing template.
     */
    public function testKnownBugCurrentTeamRouteOnGetRendersMissingTemplate(): void
    {
        $this->dispatch('/admin/teams/current');

        $this->assertResponseStatusCode(500);
    }

    /**
     * Known bug: the Trash query lists items that belong to no team, but
     * while no item is linked to any team the built DQL reads "NOT IN()"
     * and Doctrine rejects it before the page can render.
     */
    public function testKnownBugTrashPageFailsWhileNoItemIsTeamLinked(): void
    {
        $this->dispatch('/admin/trash');

        $this->assertResponseStatusCode(500);
    }

    public function testTrashPageShowsOrphanedItemsOnceAnyItemIsTeamLinked(): void
    {
        $team = $this->createTeam();
        $this->createItem([$team->id()]);
        $orphan = $this->createItem();

        $this->dispatch('/admin/trash');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('form#batch-form');
        // Each orphaned item offers a batch-selection checkbox.
        $this->assertQuery('#batch-form input[name="resource_ids[]"][value="' . $orphan->id() . '"]');
    }

    public function testItemDeleteRouteRedirectsToItemBrowse(): void
    {
        $item = $this->createItem();

        // The action builds this URL with route params the admin route
        // template ignores, so the Location ends up as /admin/Index.
        $this->dispatch('/admin/item/' . $item->id() . '/delete');

        $this->assertResponseStatusCode(302);
        $this->assertRedirectTo('/admin/Index');
    }

    public function testBatchDeleteRouteWithoutPostRedirectsToAdminRoot(): void
    {
        $this->dispatch('/admin/item/batch-delete');

        $this->assertResponseStatusCode(302);
        $this->assertRedirectTo('/admin');
    }

    public function testBatchDeleteAllRouteWithoutPostRedirectsToAdminRoot(): void
    {
        $this->dispatch('/admin/item/batch-delete-all');

        $this->assertResponseStatusCode(302);
        $this->assertRedirectTo('/admin');
    }

    // Teams routes as an editor who is a team member //

    public function testEditorMemberBrowseShowsTheirCurrentTeam(): void
    {
        [$team] = $this->editorInTeam(TeamRolePermissions::ALL);

        $this->dispatch('/admin/teams');

        $this->assertResponseStatusCode(200);
        $this->assertQueryContentRegex('h2', '/Current Team: ' . preg_quote($team->name(), '/') . '/');
    }

    /**
     * Known bug: the ACL grants every role the teamDetail action, but the
     * page reads the team through the API, whose read rule the core editor
     * role does not satisfy, so the route ends in a 403 for members.
     */
    public function testKnownBugEditorMemberTeamDetailPageForbidden(): void
    {
        [$team] = $this->editorInTeam(TeamRolePermissions::ALL);

        $this->dispatch('/admin/teams/' . $team->id());

        $this->assertResponseStatusCode(403);
    }

    public function testEditorMemberCannotOpenTeamUpdateForm(): void
    {
        [$team] = $this->editorInTeam(TeamRolePermissions::ALL);

        $this->assertRouteDeniedByAcl(
            '/admin/teams/' . $team->id() . '/update',
            'teamUpdate action of the Teams\Controller\Update controller'
        );
    }

    public function testEditorMemberCannotOpenTeamAddForm(): void
    {
        $this->editorInTeam(TeamRolePermissions::ALL);

        $this->assertRouteDeniedByAcl('/admin/teams/add', 'teamAdd action of the Teams\Controller\Add controller');
    }

    public function testEditorMemberCannotDeleteTeamByPost(): void
    {
        [$team] = $this->editorInTeam(TeamRolePermissions::ALL);

        $this->assertRouteDeniedByAcl(
            '/admin/teams/' . $team->id() . '/delete',
            'teamDelete action of the Teams\Controller\Delete controller',
            'POST',
            ['confirm' => 'Delete']
        );
        $this->assertSame(1, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team WHERE id = ?',
            [$team->id()]
        ));
    }

    public function testEditorMemberCannotOpenRoleDeleteConfirmation(): void
    {
        [, $role] = $this->editorInTeam(TeamRolePermissions::ALL);

        $this->assertRouteDeniedByAcl(
            '/admin/teams/roles/' . $role->id() . '/delete',
            'roleDelete action of the Teams\Controller\Delete controller'
        );
    }

    public function testEditorMemberCannotOpenRoleAddForm(): void
    {
        $this->editorInTeam(TeamRolePermissions::ALL);

        $this->assertRouteDeniedByAcl('/admin/teams/roles/add', 'roleAdd action of the Teams\Controller\Add controller');
    }

    public function testEditorMemberCannotOpenRolesBrowse(): void
    {
        $this->editorInTeam(TeamRolePermissions::ALL);

        $this->assertRouteDeniedByAcl('/admin/teams/roles', 'roleIndex action of the Teams\Controller\Index controller');
    }

    public function testEditorMemberCannotOpenAllTeamsPage(): void
    {
        $this->editorInTeam(TeamRolePermissions::NONE);

        $this->assertRouteDeniedByAcl('/admin/teams/all', 'all action of the Teams\Controller\Index controller');
    }

    public function testEditorMemberCannotOpenChangeCurrentTeamRoute(): void
    {
        $this->editorInTeam(TeamRolePermissions::ALL);

        $this->assertRouteDeniedByAcl(
            '/admin/teams/current',
            'currentTeam action of the Teams\Controller\Update controller'
        );
    }

    public function testEditorMemberCannotOpenItemDeleteRoute(): void
    {
        $item = $this->createItem();
        $this->editorInTeam(TeamRolePermissions::ALL);

        $this->assertRouteDeniedByAcl(
            '/admin/item/' . $item->id() . '/delete',
            'delete action of the Teams\Controller\Index controller'
        );
    }

    public function testEditorMemberCannotOpenBatchDeleteRoute(): void
    {
        $this->editorInTeam(TeamRolePermissions::ALL);

        $this->assertRouteDeniedByAcl(
            '/admin/item/batch-delete',
            'batch-delete action of the Teams\Controller\Index controller'
        );
    }

    // Helpers //

    /**
     * Creates an editor who belongs to a fresh team (its current team),
     * signs in as them, and returns the team and their team role.
     *
     * @param array $permissions Team role permission flags for the member.
     * @return array{0: TeamRepresentation, 1: TeamRoleRepresentation}
     */
    private function editorInTeam(array $permissions): array
    {
        $team = $this->createTeam();
        $role = $this->createTeamRole($permissions);
        $editor = $this->createUser('editor');
        $this->addUserToTeam($editor, $team, $role, true);
        $this->clearEntityManager();
        $this->login($editor);
        return [$team, $role];
    }

    /**
     * Dispatches a request that Omeka's dispatch-time ACL must reject,
     * and pins the action and controller named in the denial.
     *
     * @param string $url
     * @param string $denial Message fragment, "<action> action of the <controller> controller".
     * @param string|null $method
     * @param array $params
     */
    private function assertRouteDeniedByAcl(string $url, string $denial, ?string $method = null, array $params = []): void
    {
        try {
            $this->dispatch($url, $method, $params);
        } catch (PermissionDeniedException $e) {
            $this->assertStringContainsString($denial, $e->getMessage());
            return;
        }
        $this->fail("Expected an ACL denial for $url; the route dispatched instead.");
    }
}
