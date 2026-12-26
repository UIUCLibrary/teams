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

    public function testTeamEditPageSurvivesBareStringSetting(): void
    {
        $team = $this->createTeam();

        // The setting is a bare string and does not name the admin's role:
        // the page renders and the notice is shown.
        $this->setBypassRoles('editor');
        $this->dispatch('/admin/teams/' . $team->id() . '/update');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('form#team-update-form');
        $this->assertStringContainsString(
            'Users with these roles have broader privileges',
            $this->getResponse()->getContent()
        );
    }

    public function testTeamEditPageOmitsBroaderPrivilegesNoticeForListedRole(): void
    {
        $team = $this->createTeam();

        // The admin's own role is in the setting: the notice is omitted.
        $this->setBypassRoles(['global_admin']);
        $this->dispatch('/admin/teams/' . $team->id() . '/update');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('form#team-update-form');
        $this->assertStringNotContainsString(
            'Users with these roles have broader privileges',
            $this->getResponse()->getContent()
        );
    }

    public function testConfigFormNormalisesBareStringSetting(): void
    {
        $this->setBypassRoles('editor');

        $form = $this->getServiceLocator()->get('FormElementManager')
            ->get(\Teams\Form\ConfigForm::class);

        // Laminas Element::setAttribute() routes a 'value' attribute into the
        // element's value, not its attribute bag.
        $this->assertSame(
            ['editor'],
            $form->get('teams_filter_bypass_roles')->getValue()
        );
    }
}
