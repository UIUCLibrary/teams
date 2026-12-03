<?php
namespace TeamsTest\Db;

use Laminas\ServiceManager\ServiceManager;
use Omeka\Entity\Site;
use Omeka\Entity\User;
use Omeka\Permissions\Acl;
use Omeka\Service\AclFactory;
use Teams\Module;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * The module config settings that restrict which core roles may create
 * sites and users.
 *
 * Teams applies these rules to the ACL once, while bootstrapping, so each
 * test builds a fresh core ACL and applies the Teams rules to it with the
 * settings under test. Checks run as a logged-in user who is a current
 * member of a team whose role grants every Teams permission, so only the
 * settings decide the outcome.
 */
class AclSettingsTest extends DbTestCase
{
    /**
     * Returns a fresh ACL with core and Teams rules, built with the given
     * Teams settings.
     *
     * @param array $settings Teams global settings to set first.
     * @return Acl
     */
    private function aclWithSettings(array $settings): Acl
    {
        $services = $this->getServiceLocator();
        $this->assertInstanceOf(ServiceManager::class, $services);
        foreach ($settings as $name => $value) {
            $services->get('Omeka\Settings')->set($name, $value);
        }
        $acl = (new AclFactory())($services, 'Omeka\Acl');
        $services->setAllowOverride(true);
        $previous = $services->get('Omeka\Acl');
        $services->setService('Omeka\Acl', $acl);
        try {
            $module = $services->get('ModuleManager')->getModule('Teams');
            $addAclRules = new \ReflectionMethod(Module::class, 'addAclRules');
            $addAclRules->setAccessible(true);
            $addAclRules->invoke($module);
        } finally {
            $services->setService('Omeka\Acl', $previous);
            $services->setAllowOverride(false);
        }
        return $acl;
    }

    /**
     * Logs in as a new user with the given core role and full team rights.
     *
     * @param string $coreRole
     */
    private function loginAsTeamManager(string $coreRole): void
    {
        $user = $this->createUser($coreRole);
        $this->addUserToTeam($user, $this->createTeam(), $this->createTeamRole(TeamRolePermissions::ALL), true);
        $this->login($user);
        $this->clearEntityManager();
    }

    public function testSiteAdminCannotCreateUsersWhenSettingIsOff(): void
    {
        $acl = $this->aclWithSettings(['teams_site_admin_make_user' => '0']);
        $this->loginAsTeamManager('site_admin');

        $this->assertFalse($acl->userIsAllowed(User::class, 'create'));
    }

    public function testSiteAdminCanCreateUsersWhenSettingIsOn(): void
    {
        $acl = $this->aclWithSettings(['teams_site_admin_make_user' => '1']);
        $this->loginAsTeamManager('site_admin');

        $this->assertTrue($acl->userIsAllowed(User::class, 'create'));
    }

    public function testUserCreationSettingDoesNotAffectGlobalAdmins(): void
    {
        $acl = $this->aclWithSettings(['teams_site_admin_make_user' => '0']);
        $this->loginAsTeamManager('global_admin');

        $this->assertTrue($acl->userIsAllowed(User::class, 'create'));
    }

    public function testSiteAdminCannotCreateSitesWhenSettingIsOff(): void
    {
        $acl = $this->aclWithSettings(['teams_site_admin_make_site' => '0']);
        $this->loginAsTeamManager('site_admin');

        $this->assertFalse($acl->userIsAllowed(Site::class, 'create'));
    }

    public function testSiteAdminCanCreateSitesWhenSettingIsOn(): void
    {
        $acl = $this->aclWithSettings(['teams_site_admin_make_site' => '1']);
        $this->loginAsTeamManager('site_admin');

        $this->assertTrue($acl->userIsAllowed(Site::class, 'create'));
    }

    public function testEditorCannotCreateSitesWhenSettingIsOff(): void
    {
        $acl = $this->aclWithSettings(['teams_editor_make_site' => '0']);
        $this->loginAsTeamManager('editor');

        $this->assertFalse($acl->userIsAllowed(Site::class, 'create'));
    }

    public function testUpgradeTurnsOnUserCreationWhereTheSettingWasNeverSaved(): void
    {
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $settings->delete('teams_site_admin_make_user');

        $this->teamsModule()->upgrade('4.2.0', '4.2.1', $this->getServiceLocator());

        $this->assertSame('1', $settings->get('teams_site_admin_make_user'));
    }

    public function testUpgradeKeepsASavedUserCreationSetting(): void
    {
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $settings->set('teams_site_admin_make_user', '0');

        $this->teamsModule()->upgrade('4.2.0', '4.2.1', $this->getServiceLocator());

        $this->assertSame('0', $settings->get('teams_site_admin_make_user'));
    }

    public function testFreshInstallAllowsSiteAdminsToCreateUsers(): void
    {
        $this->assertSame('1', $this->getServiceLocator()->get('Omeka\Settings')->get('teams_site_admin_make_user'));
    }

    private function teamsModule(): Module
    {
        return $this->getServiceLocator()->get('ModuleManager')->getModule('Teams');
    }
}
