<?php
namespace TeamsTest\Http;

use TeamsTest\HttpControllerTestCase;

/**
 * Pins how the teams_filter_bypass_roles setting shapes the two Module
 * bypass hooks: bypassTeamsSortSelector (the bypass-team-filter sort
 * selector on browse pages) and bypassTeamFilterOnAdvancedSearch (the
 * advanced-search partial). Array settings are used as configured; a bare
 * string setting is treated as a one-element role list.
 */
class BypassRolesSettingTest extends HttpControllerTestCase
{
    private function setBypassRoles($value): void
    {
        $this->getServiceLocator()->get('Omeka\Settings')
            ->set('teams_filter_bypass_roles', $value);
    }

    public function testEditorListedInArraySettingSeesTheBypassSortSelector(): void
    {
        $this->setBypassRoles(['global_admin', 'editor']);
        $this->login($this->createUser('editor'));

        $this->dispatch('/admin/item');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('#bypassTeams select[name="bypass_team_filter"]');

        $this->loginAsAdmin();
        $this->dispatch('/admin/item');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('#bypassTeams select[name="bypass_team_filter"]');
    }

    public function testStringSettingDoesNotBreakTheBrowsePage(): void
    {
        $this->setBypassRoles('editor');
        $this->login($this->createUser('editor'));

        $this->dispatch('/admin/item');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('#bypassTeams select[name="bypass_team_filter"]');

        $this->loginAsAdmin();
        $this->dispatch('/admin/item');

        $this->assertResponseStatusCode(200);
        $this->assertQueryCount('#bypassTeams', 0);
    }

    public function testEditorNotListedInSettingDoesNotSeeTheBypassSortSelector(): void
    {
        $this->setBypassRoles(['global_admin']);
        $this->login($this->createUser('editor'));

        $this->dispatch('/admin/item');

        $this->assertResponseStatusCode(200);
        $this->assertQueryCount('#bypassTeams', 0);
    }

    public function testStringSettingDoesNotBreakTheAdvancedSearchPage(): void
    {
        $this->setBypassRoles('editor');

        $this->dispatch('/admin/item/search');

        $this->assertResponseStatusCode(200);
    }
}
