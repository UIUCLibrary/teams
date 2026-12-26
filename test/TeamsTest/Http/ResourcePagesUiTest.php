<?php
namespace TeamsTest\Http;

use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ItemSetRepresentation;
use Omeka\Api\Representation\MediaRepresentation;
use TeamsTest\HttpControllerTestCase;

/**
 * Pins the Teams UI that Module.php injects into core Omeka admin resource
 * pages: the Teams section-nav tab, the teams panel on show pages
 * (view.show.after), the team form on edit pages (view.edit.form.after) and
 * the no-id team form on add pages (view.add.form.after).
 */
class ResourcePagesUiTest extends HttpControllerTestCase
{
    private const HTML = '<p>Teams fixture media</p>';

    // Show pages //

    public function testItemShowPageShowsTeamsTabAndTeamsPanel(): void
    {
        $team = $this->createTeam();
        $item = $this->createItem([$team->id()]);

        $this->dispatch('/admin/item/' . $item->id());

        $this->assertResponseStatusCode(200);
        $this->assertTeamsTab();
        $this->assertQuery('#teams');
        $this->assertQueryContentRegex('#teams', '/linked to this/');
        $this->assertQueryContentRegex('#teams ul li a', '/' . preg_quote($team->name(), '/') . '/');
    }

    public function testItemSetShowPageShowsTeamsTabAndTeamsPanel(): void
    {
        $team = $this->createTeam();
        $itemSet = $this->createItemSet([$team->id()]);

        $this->dispatch('/admin/item-set/' . $itemSet->id());

        $this->assertResponseStatusCode(200);
        $this->assertTeamsTab();
        $this->assertQuery('#teams');
        $this->assertQueryContentRegex('#teams', '/linked to this/');
        $this->assertQueryContentRegex('#teams ul li a', '/' . preg_quote($team->name(), '/') . '/');
    }

    public function testMediaShowPageShowsTeamsTabAndTeamsPanel(): void
    {
        $team = $this->createTeam();
        $item = $this->createItem([$team->id()]);
        $media = $this->createMedia($item);

        $this->dispatch('/admin/media/' . $media->id());

        $this->assertResponseStatusCode(200);
        $this->assertTeamsTab();
        $this->assertQuery('#teams');
        $this->assertQueryContentRegex('#teams', '/linked to this/');
        $this->assertQueryContentRegex('#teams ul li a', '/' . preg_quote($team->name(), '/') . '/');
    }

    public function testShowPageWithoutTeamsShowsNoneLinkedMessage(): void
    {
        $item = $this->createItem();

        $this->dispatch('/admin/item/' . $item->id());

        $this->assertResponseStatusCode(200);
        $this->assertTeamsTab();
        $this->assertQueryContentRegex('#teams .team-no-teams', '/No teams are linked to this item/');
    }

    // Edit pages //

    public function testItemEditPageShowsTeamsTabAndTeamForm(): void
    {
        $team = $this->createTeam();
        $item = $this->createItem([$team->id()]);

        $this->dispatch('/admin/item/' . $item->id() . '/edit');

        $this->assertResponseStatusCode(200);
        $this->assertTeamsTab();
        $this->assertQuery('fieldset#teams');
        $this->assertQueryContentContains('#teams legend', 'Teams');
        $this->assertQueryContentRegex('#team-resources', '/' . preg_quote($team->name(), '/') . '/');
        $this->assertQuery('#team-resources input[name="existing_team[]"]');
        $this->assertQuery('#team-selector');
    }

    public function testItemSetEditPageShowsTeamsTabAndTeamForm(): void
    {
        $team = $this->createTeam();
        $itemSet = $this->createItemSet([$team->id()]);

        $this->dispatch('/admin/item-set/' . $itemSet->id() . '/edit');

        $this->assertResponseStatusCode(200);
        $this->assertTeamsTab();
        $this->assertQuery('fieldset#teams');
        $this->assertQueryContentRegex('#team-resources', '/' . preg_quote($team->name(), '/') . '/');
        $this->assertQuery('#team-resources input[name="existing_team[]"]');
        $this->assertQuery('#team-selector');
    }

    public function testMediaEditPageShowsTeamsTabAndTeamForm(): void
    {
        $team = $this->createTeam();
        $item = $this->createItem([$team->id()]);
        $media = $this->createMedia($item);

        $this->dispatch('/admin/media/' . $media->id() . '/edit');

        $this->assertResponseStatusCode(200);
        $this->assertTeamsTab();
        $this->assertQuery('fieldset#teams');
        $this->assertQueryContentRegex('#team-resources', '/' . preg_quote($team->name(), '/') . '/');
        $this->assertQuery('#team-resources input[name="existing_team[]"]');
        $this->assertQuery('#team-selector');
    }

    public function testEditPageWithNoTeamsShowsNoTeamsHint(): void
    {
        $item = $this->createItem();

        $this->dispatch('/admin/item/' . $item->id() . '/edit');

        $this->assertResponseStatusCode(200);
        $this->assertTeamsTab();
        $this->assertQuery('fieldset#teams');
        $this->assertQueryContentRegex('fieldset#teams', '/There are no teams for this resource\\./');
    }

    // Add pages //

    public function testItemAddPageShowsTeamFormWithoutId(): void
    {
        $team = $this->createTeam();
        $this->addUserToTeam($this->currentUser(), $team, $this->createTeamRole(), true);

        $this->dispatch('/admin/item/add');

        $this->assertResponseStatusCode(200);
        $this->assertTeamsTab();
        $this->assertQuery('fieldset#teams');
        $this->assertQueryContentRegex('#team-resources', '/\\(default\\)/');
        $this->assertQuery('#team-resources input[name="add_team[]"]');
        $this->assertQuery('#team-selector');
    }

    public function testItemSetAddPageShowsTeamFormWithoutId(): void
    {
        $team = $this->createTeam();
        $this->addUserToTeam($this->currentUser(), $team, $this->createTeamRole(), true);

        $this->dispatch('/admin/item-set/add');

        $this->assertResponseStatusCode(200);
        $this->assertTeamsTab();
        $this->assertQuery('fieldset#teams');
        $this->assertQueryContentRegex('#team-resources', '/\\(default\\)/');
        $this->assertQuery('#team-resources input[name="add_team[]"]');
        $this->assertQuery('#team-selector');
    }

    /**
     * The current behaviour when the logged-in user belongs to no team: the
     * add page disables every Add button with an inline script instead of
     * rendering a usable default team.
     */
    public function testAddPageWithNoTeamDisablesSubmitButton(): void
    {
        $this->dispatch('/admin/item/add');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('fieldset#teams');
        $content = $this->getResponse()->getContent();
        $this->assertStringContainsString('button:contains("Add")', $content);
        $this->assertStringContainsString('prop("disabled",true)', $content);
    }

    // Helpers //

    /**
     * Asserts the Teams tab was added to the page's section navigation.
     */
    private function assertTeamsTab(): void
    {
        $this->assertQuery('nav.section-nav a[href="#teams"]');
        $this->assertQueryContentContains('nav.section-nav a[href="#teams"]', 'Teams');
    }

    /**
     * Creates an item set, optionally belonging to teams.
     *
     * The create must carry the form-only add_team key: Module::itemSetCreate
     * reads it unconditionally from the request content.
     *
     * @param int[] $teamIds
     * @return ItemSetRepresentation
     */
    private function createItemSet(array $teamIds = []): ItemSetRepresentation
    {
        return $this->api()->create('item_sets', [
            'o:title' => $this->uniqueName('Item set'),
            'add_team' => $teamIds,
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
