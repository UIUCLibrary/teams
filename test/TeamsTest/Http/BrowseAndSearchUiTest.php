<?php

namespace TeamsTest\Http;

use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ItemSetRepresentation;
use Omeka\Api\Representation\MediaRepresentation;
use TeamsTest\HttpControllerTestCase;

/**
 * Pins the Teams UI that Module.php injects into core Omeka admin browse and
 * search pages: the change-team form on browse pages
 * (teamSelectorBrowse on view.browse.before), the bypass-team-filter sort
 * selector for roles listed in teams_filter_bypass_roles
 * (bypassTeamsSortSelector on view.browse.before), and the team selector
 * partial on the advanced search pages (advancedSearch on
 * view.advanced_search, echoing teamSelectorAdvancedSearch).
 */
class BrowseAndSearchUiTest extends HttpControllerTestCase
{
    private const HTML = '<p>Teams fixture media</p>';

    // Browse pages: the #change_team form //

    public function testItemBrowsePageShowsChangeTeamForm(): void
    {
        $this->createItem();

        $this->dispatch('/admin/item');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('#change_team');
        $this->assertQuery('#change_team select[name="team_id"]');
    }

    public function testItemSetBrowsePageShowsChangeTeamForm(): void
    {
        $this->createItemSet();

        $this->dispatch('/admin/item-set');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('#change_team');
        $this->assertQuery('#change_team select[name="team_id"]');
    }

    public function testMediaBrowsePageShowsChangeTeamForm(): void
    {
        $this->createMedia($this->createItem());

        $this->dispatch('/admin/media');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('#change_team');
        $this->assertQuery('#change_team select[name="team_id"]');
    }

    public function testResourceTemplateBrowsePageShowsChangeTeamForm(): void
    {
        // Creating a template without the form's team key links it to the
        // creator's current team, and that lookup only works with one; see
        // testKnownBugResourceTemplateCreateWithoutCurrentTeamCrashes.
        $team = $this->createTeam();
        $this->addUserToTeam($this->currentUser(), $team, $this->createTeamRole(), true);
        $this->api()->create('resource_templates', ['o:label' => $this->uniqueName('Template')]);

        $this->dispatch('/admin/resource-template');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('#change_team');
        $this->assertQuery('#change_team select[name="team_id"]');
    }

    public function testSiteBrowsePageShowsChangeTeamForm(): void
    {
        $this->createSite();

        $this->dispatch('/admin/site');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('#change_team');
        $this->assertQuery('#change_team select[name="team_id"]');
    }

    public function testAssetBrowsePageShowsChangeTeamForm(): void
    {
        $this->createAsset();

        $this->dispatch('/admin/asset');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('#change_team');
        $this->assertQuery('#change_team select[name="team_id"]');
    }

    public function testUserBrowsePageShowsChangeTeamForm(): void
    {
        $this->createUser();

        $this->dispatch('/admin/user');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('#change_team');
        $this->assertQuery('#change_team select[name="team_id"]');
    }

    /**
     * With at least one resource listed, the form names the resource type and
     * says the results are scoped to the current team.
     */
    public function testItemBrowsePageLabelsResourcesOfCurrentTeam(): void
    {
        $this->createItem();

        $this->dispatch('/admin/item');

        $this->assertResponseStatusCode(200);
        $this->assertQueryContentRegex('#change_team label', '/Showing items for your current team/');
    }

    // Browse pages: the bypass-team-filter selector //

    public function testGlobalAdminBrowsePageShowsBypassTeamsSelector(): void
    {
        $this->createItem();

        $this->dispatch('/admin/item');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('#bypassTeams select[name="bypass_team_filter"]');
        $this->assertQueryContentContains('#bypassTeams option[value="true"]', 'Team Filter Off');
    }

    public function testEditorBrowsePageOmitsBypassTeamsSelector(): void
    {
        $this->createItem();
        $this->login($this->createUser('editor'));

        $this->dispatch('/admin/item');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('#change_team');
        $this->assertQueryCount('#bypassTeams', 0);
    }

    // Advanced search pages: the team selector partial //

    public function testItemAdvancedSearchIncludesTeamSelectorPartial(): void
    {
        $this->dispatch('/admin/item/search');

        $this->assertResponseStatusCode(200);
        $this->assertQueryContentContains('#by-team-label', 'Within current team');
        $this->assertQuery('#teams #team_options');
    }

    /**
     * Known bug: Module.php attaches the advanced-search team selector to
     * SiteAdmin\Index, but this Omeka S version has no advanced search page
     * for sites, so the partial can never render.
     */
    public function testKnownBugSiteAdminHasNoAdvancedSearchPage(): void
    {
        $this->dispatch('/admin/site/search');

        $this->assertResponseStatusCode(404);
        $this->assertQueryCount('#by-team-label', 0);
    }

    /**
     * Known bug: creating a resource template without the form's
     * o-module-teams:Team key (e.g. through the API) falls back to the
     * creator's current team; when they have none, TeamResourceTemplate is
     * constructed with a null Team and PHP throws a TypeError.
     */
    public function testKnownBugResourceTemplateCreateWithoutCurrentTeamCrashes(): void
    {
        try {
            $this->api()->create('resource_templates', ['o:label' => $this->uniqueName('Template')]);
            $this->fail('Resource template creation without a current team unexpectedly succeeded.');
        } catch (\TypeError $e) {
            $this->assertStringContainsString('TeamResourceTemplate::__construct()', $e->getMessage());
        }
    }

    // Helpers //

    /**
     * Creates an item set through the API.
     *
     * The create must carry the form-only add_team key: Module::itemSetCreate
     * reads it unconditionally from the request content.
     *
     * @return ItemSetRepresentation
     */
    private function createItemSet(): ItemSetRepresentation
    {
        return $this->api()->create('item_sets', [
            'o:title' => $this->uniqueName('Item set'),
            'add_team' => [],
        ])->getContent();
    }

    /**
     * Adds an html media to an item through the media API.
     *
     * @param ItemRepresentation $item
     * @return MediaRepresentation
     */
    private function createMedia(ItemRepresentation $item): MediaRepresentation
    {
        return $this->api()->create('media', [
            'o:item' => ['o:id' => $item->id()],
            'o:ingester' => 'html',
            'html' => self::HTML,
        ])->getContent();
    }
}
