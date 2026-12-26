<?php
namespace TeamsTest\Http;

use Omeka\Api\Representation\ItemSetRepresentation;
use Omeka\Api\Representation\ResourceTemplateRepresentation;
use TeamsTest\HttpControllerTestCase;

/**
 * Pins the Teams form and partial UI that Module.php injects into core Omeka
 * pages: the team sections on user show/edit pages, the team, default team,
 * team role and default site elements of the user form, the Teams element of
 * the site form plus the site-pool message and the auto-assign note, the
 * Teams element of the resource template add/edit/import forms, the Teams
 * element and details sidebar of assets, and the Add/Remove team selects of
 * the item batch edit form.
 */
class FormsUiTest extends HttpControllerTestCase
{
    // User pages //

    public function testUserShowPageListsTeamNamesWithTeamRoles(): void
    {
        $team = $this->createTeam();
        $role = $this->createTeamRole();
        $user = $this->createUser();
        $this->addUserToTeam($user, $team, $role);

        $this->dispatch('/admin/user/' . $user->getId());

        $this->assertResponseStatusCode(200);
        $this->assertQueryContentContains('dt', 'Team(s)');
        $this->assertXpathQueryCount(
            sprintf('//dd[contains(., "%s (%s)")]', $team->name(), $role->name()),
            1
        );
    }

    public function testUserShowPageForUserWithoutTeamsListsNoValues(): void
    {
        $user = $this->createUser();

        $this->dispatch('/admin/user/' . $user->getId());

        $this->assertResponseStatusCode(200);
        $this->assertQueryContentContains('dt', 'Team(s)');
        // The partial still renders the Team(s) property, with no values.
        $this->assertXpathQueryCount(
            '//dt[contains(., "Team(s)")]/following-sibling::dd',
            0
        );
    }

    public function testUserEditPageOffersTeamDefaultTeamAndTeamRoleSelects(): void
    {
        $team = $this->createTeam();
        $this->createTeamRole();
        $user = $this->createUser();

        $this->dispatch('/admin/user/' . $user->getId() . '/edit');

        $this->assertResponseStatusCode(200);
        // Global admins get the flat all-team select, whose sentinel option
        // lets them create a team from within the user form.
        $this->assertSelectHasOption('team', $team->name());
        $this->assertSelectHasOption('team', '~~Add New Team~~');
        $this->assertXpathQueryCount('//select[@id="team"]', 1);
        $this->assertQueryContentContains('select#default_team option', $team->name());
        $this->assertXpathQueryCount('//select[@id="default_team"]', 1);
        $this->assertXpathQueryCount('//select[@id="team_role"]', 1);
    }

    public function testUserEditPageScriptMarksCurrentTeamsAndRoles(): void
    {
        $team = $this->createTeam();
        $role = $this->createTeamRole();
        $user = $this->createUser();
        $this->addUserToTeam($user, $team, $role);

        $this->dispatch('/admin/user/' . $user->getId() . '/edit');

        $this->assertResponseStatusCode(200);
        $content = $this->getResponse()->getContent();
        $this->assertStringContainsString('let current_teams = [' . $team->id() . ']', $content);
        $this->assertStringContainsString('let current_roles = [' . $role->id() . ']', $content);
    }

    public function testUserAddPageExposesTeamRolesAsJavaScriptData(): void
    {
        $role = $this->createTeamRole();

        $this->dispatch('/admin/user/add');

        $this->assertResponseStatusCode(200);
        $content = $this->getResponse()->getContent();
        // The user form's role selects are filled by chosen-trigger.js from
        // this inline map of team role id to name.
        $this->assertStringContainsString('let role_array = {', $content);
        $this->assertStringContainsString('"' . $role->id() . '":"' . $role->name() . '"', $content);
    }

    public function testUserAddPageWithoutTeamRolesOmitsTeamSelects(): void
    {
        // Teams adds the team elements only once at least one team and one
        // team role exist; a fresh install has neither.
        $this->dispatch('/admin/user/add');

        $this->assertResponseStatusCode(200);
        $content = $this->getResponse()->getContent();
        $this->assertStringNotContainsString('role_array', $content);
        $this->assertXpathQueryCount('//select[@id="team"]', 0);
        $this->assertXpathQueryCount('//select[@id="default_team"]', 0);
        $this->assertXpathQueryCount('//select[@id="team_role"]', 0);
    }

    public function testUserFormDefaultSitesListOnlyTeamLinkedSitesGroupedByTeam(): void
    {
        $team = $this->createTeam();
        $linked = $this->createSite([$team->id()]);
        $unlinked = $this->createSite();
        $user = $this->createUser();

        $this->dispatch('/admin/user/' . $user->getId() . '/edit');

        $this->assertResponseStatusCode(200);
        // Core's permission-filtered site select is replaced by a Teams select
        // built from team_site rows, one option group per team.
        $this->assertXpathQueryCount('//select[@id="default_sites"]', 1);
        $this->assertXpathQueryCount(
            sprintf('//select[@id="default_sites"]/optgroup[@label="%s"]/option[@value="%d"]', $team->name(), $linked->id()),
            1
        );
        $this->assertXpathQueryCount(
            sprintf('//select[@id="default_sites"]/option[@value="%d"]', $unlinked->id()),
            0
        );
    }

    // Site pages //

    public function testSiteAddFormHasTeamsElementListingOtherTeams(): void
    {
        $team = $this->createTeam();

        $this->dispatch('/admin/site/add');

        $this->assertResponseStatusCode(200);
        $this->assertXpathQueryCount('//select[@id="team_selected"][@name="team[]"]', 1);
        $this->assertOptionGroupOption('team_selected', 'Other Teams', $team->name());
    }

    public function testSiteAddFormExplainsSitePoolsAreSuperseded(): void
    {
        $this->dispatch('/admin/site/add');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('p#team.section');
        $this->assertQueryContentRegex('p#team', '/Site Pools superseded by the Teams Module/');
    }

    public function testSiteEditFormHasTeamsElementAndScriptSelectsItsTeams(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite([$team->id()]);

        $this->dispatch('/admin/site/s/' . $site->slug());

        $this->assertResponseStatusCode(200);
        $this->assertXpathQueryCount('//select[@id="team_selected"][@name="team[]"]', 1);
        $this->assertStringContainsString(
            'let current_teams = [' . $team->id() . ']',
            $this->getResponse()->getContent()
        );
    }

    public function testSiteSettingsFormNotesAutoAssignIsManagedByTeams(): void
    {
        $site = $this->createSite();

        $this->dispatch('/admin/site/s/' . $site->slug());

        $this->assertResponseStatusCode(200);
        $this->assertPageContains(
            'The Teams Module manages how items become associated with sites'
        );
        // Current behaviour: the core control stays on the page, annotated.
        $this->assertQuery('input#assign_new_items');
    }

    // Resource template pages //

    public function testResourceTemplateAddFormHasTeamsElement(): void
    {
        $team = $this->createTeam();

        $this->dispatch('/admin/resource-template/add');

        $this->assertResponseStatusCode(200);
        $this->assertXpathQueryCount('//select[@id="team"][@name="o-module-teams:Team[]"]', 1);
        $this->assertOptionGroupOption('team', 'Other Teams', $team->name());
    }

    public function testResourceTemplateAddFormWithoutCurrentTeamDisablesSubmit(): void
    {
        // The logged-in global admin belongs to no team.
        $this->dispatch('/admin/resource-template/add');

        $this->assertResponseStatusCode(200);
        $content = $this->getResponse()->getContent();
        $this->assertStringContainsString('let current_teams = 0;', $content);
        $this->assertStringContainsString('button:contains("Add")', $content);
        $this->assertStringContainsString('prop("disabled",true)', $content);
    }

    public function testResourceTemplateEditFormHasTeamsElementAndScriptSelectsItsTeams(): void
    {
        $team = $this->createTeam();
        $resourceTemplate = $this->createResourceTemplate([$team->id()]);

        $this->dispatch('/admin/resource-template/' . $resourceTemplate->id() . '/edit');

        $this->assertResponseStatusCode(200);
        $this->assertXpathQueryCount('//select[@id="team"][@name="o-module-teams:Team[]"]', 1);
        $this->assertStringContainsString(
            'let current_teams = [' . $team->id() . ']',
            $this->getResponse()->getContent()
        );
    }

    /**
     * Known bug: Module.php adds the Teams element on the resource template's
     * view.import.form.before event, but Omeka's import template triggers no
     * view.* event at all, so the element never reaches the import form.
     */
    public function testKnownBugResourceTemplateImportFormHasNoTeamsElement(): void
    {
        $this->createTeam();

        $this->dispatch('/admin/resource-template/import');

        $this->assertResponseStatusCode(200);
        $this->assertStringNotContainsString('o-module-teams:Team', $this->getResponse()->getContent());
    }

    // Asset pages //

    public function testAssetEditFormHasRequiredTeamsElementForAssignedAsset(): void
    {
        $team = $this->createTeam();
        $asset = $this->createAsset();
        $this->addAssetToTeams($asset->getId(), [$team->id()]);

        $this->dispatch('/admin/asset/' . $asset->getId() . '/edit');

        $this->assertResponseStatusCode(200);
        // Unlike other Teams elements, the asset one is required and hints
        // that nothing is assigned yet.
        $this->assertXpathQueryCount(
            '//select[@id="team"][@name="o-module-teams:Team[]"][@required]'
            . '[@data-placeholder="No Teams Assigned Yet"]',
            1
        );
        $this->assertSelectHasOption('team', $team->name());
    }

    public function testAssetDetailsSidebarListsAssignedTeams(): void
    {
        $team = $this->createTeam();
        $asset = $this->createAsset();
        $this->addAssetToTeams($asset->getId(), [$team->id()]);

        $this->dispatch('/admin/asset/' . $asset->getId() . '/show-details');

        $this->assertResponseStatusCode(200);
        $this->assertQueryContentContains('.meta-group h4', 'Teams');
        $this->assertQueryContentContains('.meta-group .value ul li', $team->name());
    }

    public function testAssetDetailsSidebarWithoutTeamsListsNoTeam(): void
    {
        $asset = $this->createAsset();

        $this->dispatch('/admin/asset/' . $asset->getId() . '/show-details');

        $this->assertResponseStatusCode(200);
        // The heading is rendered even when the asset belongs to no team.
        $this->assertQueryContentContains('.meta-group h4', 'Teams');
        $this->assertQueryCount('.meta-group .value ul li', 0);
    }

    // Batch edit //

    public function testItemBatchEditFormOffersAddAndRemoveTeamSelects(): void
    {
        $team = $this->createTeam();
        $item = $this->createItem();

        $this->dispatch('/admin/item/batch-edit', 'POST', ['resource_ids' => [$item->id()]]);

        $this->assertResponseStatusCode(200);
        $this->assertXpathQueryCount('//select[@name="add_team[]"]', 1);
        $this->assertQueryContentContains('label', 'Add resource to Teams');
        $this->assertXpathQueryCount('//select[@name="remove_team[]"]', 1);
        $this->assertQueryContentContains('label', 'Remove resources from teams');
        $this->assertOption('add_team[]', $team->id(), $team->name());
        $this->assertOption('remove_team[]', $team->id(), $team->name());
    }

    public function testItemSetBatchEditFormHasNoTeamSelects(): void
    {
        $itemSet = $this->createItemSet();

        $this->dispatch('/admin/item-set/batch-edit', 'POST', ['resource_ids' => [$itemSet->id()]]);

        $this->assertResponseStatusCode(200);
        // Teams adds the selects only to the item batch edit form.
        $this->assertXpathQueryCount('//select[@name="add_team[]"]', 0);
        $this->assertXpathQueryCount('//select[@name="remove_team[]"]', 0);
    }

    // Helpers //

    /**
     * Asserts the rendered page contains some text somewhere in its markup.
     *
     * @param string $text
     */
    private function assertPageContains(string $text): void
    {
        $this->assertStringContainsString($text, $this->getResponse()->getContent());
    }

    /**
     * Asserts a select on the page offers an option with this label, whether
     * the option stands alone or inside one of the select's option groups.
     *
     * @param string $selectId
     * @param string $label
     */
    private function assertSelectHasOption(string $selectId, string $label): void
    {
        $this->assertXpathQueryCount(
            sprintf('//select[@id="%s"]//option[.="%s"]', $selectId, $label),
            1
        );
    }

    /**
     * Asserts a select on the page offers an option with this value and label,
     * whether the option stands alone or inside one of the select's groups.
     *
     * @param string $selectName The element's field name, brackets included.
     * @param int $value
     * @param string $label
     */
    private function assertOption(string $selectName, int $value, string $label): void
    {
        $this->assertXpathQueryCount(
            sprintf('//select[@name="%s"]//option[@value="%d"][.="%s"]', $selectName, $value, $label),
            1
        );
    }

    /**
     * Asserts a select on the page has an option group containing the option.
     *
     * @param string $selectId
     * @param string $groupLabel
     * @param string $optionLabel
     */
    private function assertOptionGroupOption(string $selectId, string $groupLabel, string $optionLabel): void
    {
        $this->assertXpathQueryCount(
            sprintf('//select[@id="%s"]/optgroup[@label="%s"]/option[.="%s"]', $selectId, $groupLabel, $optionLabel),
            1
        );
    }

    /**
     * Creates a resource template belonging to teams through the API.
     *
     * The create must name at least one team: Teams' resource template
     * listener otherwise falls back to the current user's current team.
     *
     * @param int[] $teamIds
     * @return ResourceTemplateRepresentation
     */
    private function createResourceTemplate(array $teamIds): ResourceTemplateRepresentation
    {
        return $this->api()->create('resource_templates', [
            'o:label' => $this->uniqueName('Template'),
            'o-module-teams:Team' => $teamIds,
        ])->getContent();
    }

    /**
     * Creates an item set through the API.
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
}
