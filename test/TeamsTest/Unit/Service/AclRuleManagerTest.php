<?php
namespace TeamsTest\Unit\Service;

use Laminas\Permissions\Acl\Acl;
use Omeka\Entity\Item;
use Omeka\Test\TestCase;
use Teams\Acl\TeamRolePermissionAssertion;
use Teams\Api\Adapter\TeamResourceAdapter;
use Teams\Entity\TeamResource;
use Teams\Entity\TeamRole;
use Teams\Service\AclRuleManager;

class AclRuleManagerTest extends TestCase
{
    /**
     * Builds an ACL with the core roles and every resource the rule manager
     * configures, granted the way Omeka\Service\AclFactory grants them:
     * global and site admins on everything, editors on specific item privileges.
     */
    private function buildAcl(): Acl
    {
        $acl = new Acl();
        foreach (['researcher', 'editor', 'site_admin', 'global_admin'] as $role) {
            $acl->addRole($role);
        }
        $resources = array_merge(
            TeamRolePermissionAssertion::RESOURCE_ENTITIES_FOR_ACL,
            TeamRolePermissionAssertion::SITE_ENTITIES_FOR_ACL,
            TeamRolePermissionAssertion::RESOURCE_ADAPTERS_FOR_ACL,
            TeamRolePermissionAssertion::SITE_ADAPTERS_FOR_ACL,
            TeamRolePermissionAssertion::JOIN_ADAPTERS_FOR_ACL,
            ['Teams\Controller\Index', 'Teams\Controller\Add', 'Teams\Controller\Update', TeamRole::class]
        );
        foreach ($resources as $resource) {
            $acl->addResource($resource);
        }
        $acl->allow(['global_admin', 'site_admin']);
        $acl->allow('editor', Item::class, ['create', 'update', 'delete']);
        return $acl;
    }

    private function applyRules(Acl $acl, bool $teamAllows): void
    {
        $assertion = $this->createMock(TeamRolePermissionAssertion::class);
        $assertion->method('assert')->willReturn($teamAllows);
        (new AclRuleManager($assertion))->applyRules($acl);
    }

    public function testSiteAdminLosesCorePrivilegeWhenTeamDenies(): void
    {
        $acl = $this->buildAcl();

        $this->applyRules($acl, false);

        $this->assertFalse($acl->isAllowed('site_admin', Item::class, 'update'));
    }

    public function testSiteAdminKeepsCorePrivilegeWhenTeamAllows(): void
    {
        $acl = $this->buildAcl();

        $this->applyRules($acl, true);

        $this->assertTrue($acl->isAllowed('site_admin', Item::class, 'update'));
    }

    public function testEditorIsGrantedPrivilegeOnlyWhenTeamAllows(): void
    {
        $denied = $this->buildAcl();
        $allowed = $this->buildAcl();

        $this->applyRules($denied, false);
        $this->applyRules($allowed, true);

        $this->assertFalse($denied->isAllowed('editor', Item::class, 'update'));
        $this->assertTrue($allowed->isAllowed('editor', Item::class, 'update'));
    }

    public function testGlobalAdminIsUnaffected(): void
    {
        $acl = $this->buildAcl();

        $this->applyRules($acl, false);

        $this->assertTrue($acl->isAllowed('global_admin', Item::class, 'update'));
    }

    public function testResearcherIsNeverGrantedCorePrivilegesByTeams(): void
    {
        $acl = $this->buildAcl();

        $this->applyRules($acl, true);

        $this->assertFalse($acl->isAllowed('researcher', Item::class, 'create'));
    }

    public function testResearcherIsGrantedTeamsOwnEntitiesWhenTeamAllows(): void
    {
        $acl = $this->buildAcl();

        $this->applyRules($acl, true);

        $this->assertTrue($acl->isAllowed('researcher', TeamResource::class, 'create'));
    }

    public function testJoinAdaptersAreGrantedPrivilegeOnlyWhenTeamAllows(): void
    {
        $denied = $this->buildAcl();
        $allowed = $this->buildAcl();

        $this->applyRules($denied, false);
        $this->applyRules($allowed, true);

        foreach (TeamRolePermissionAssertion::JOIN_ADAPTERS_FOR_ACL as $adapter) {
            $this->assertFalse($denied->isAllowed('editor', $adapter, 'create'), $adapter);
            $this->assertTrue($allowed->isAllowed('editor', $adapter, 'create'), $adapter);
        }
    }

    public function testSiteAdminLosesJoinAdapterPrivilegeWhenTeamDenies(): void
    {
        $denied = $this->buildAcl();
        $allowed = $this->buildAcl();

        $this->applyRules($denied, false);
        $this->applyRules($allowed, true);

        $this->assertFalse($denied->isAllowed('site_admin', TeamResourceAdapter::class, 'create'));
        $this->assertTrue($allowed->isAllowed('site_admin', TeamResourceAdapter::class, 'create'));
    }
}
