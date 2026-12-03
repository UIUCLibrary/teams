<?php
namespace TeamsTest\Http;

use Laminas\Form\Element\Csrf;
use Laminas\Form\Form;
use TeamsTest\HttpControllerTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * The module configuration form.
 */
class ModuleConfigTest extends HttpControllerTestCase
{
    public function testConfigFormOffersRebuild(): void
    {
        $this->dispatch('/admin/module/configure?id=Teams');

        $this->assertResponseStatusCode(200);
        $this->assertQuery('input#teams_sync_site_permissions[type="submit"]');
    }

    public function testRebuildButtonRepairsTeamDerivedCoreState(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite([$team->id()]);
        $itemId = $this->createItem([$team->id()])->id();
        $user = $this->createUser();
        $this->addUserToTeam($user, $team, $this->createTeamRole(TeamRolePermissions::ALL));
        $this->connection()->executeStatement('DELETE FROM item_site WHERE item_id = ?', [$itemId]);
        $this->connection()->executeStatement('DELETE FROM site_permission WHERE site_id = ?', [$site->id()]);
        $this->clearEntityManager();

        $this->dispatch('/admin/module/configure?id=Teams', 'POST', [
            'teams_site_admin_make_site' => '1',
            'teams_editor_make_site' => '0',
            'teams_site_admin_make_user' => '1',
            'teams_filter_bypass_roles' => [],
            'teams_sync_site_permissions' => 'Rebuild',
            'module_Teams_configure_csrf' => $this->csrfToken('module_Teams_configure'),
        ]);

        $this->assertRedirectTo('/admin/module');
        $this->assertSame(1, $this->itemSiteCount([$itemId], $site->id()));
        $this->assertSame([$user->getId() => 'admin'], $this->sitePermissionRoles([$user->getId()], $site->id()));
    }

    private function csrfToken(string $formName): string
    {
        $form = $this->getServiceLocator()->get('FormElementManager')->get(Form::class, ['name' => $formName]);
        $csrf = $form->get($formName . '_csrf');
        assert($csrf instanceof Csrf);
        return $csrf->getValue();
    }
}
