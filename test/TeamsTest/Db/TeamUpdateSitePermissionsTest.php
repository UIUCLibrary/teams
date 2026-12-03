<?php
namespace TeamsTest\Db;

use Omeka\Entity\User;
use Teams\Api\Representation\TeamRepresentation;
use Teams\Api\Representation\TeamRoleRepresentation;
use Teams\Entity\TeamUser;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Site permissions follow the sites and members saved by the team edit form.
 *
 * These drive Api\Manager::update('team', ...) with the payload
 * UpdateController::teamUpdateAction() sends, rather than creating team-site
 * and team-user rows through their own adapters. TeamAdapter::update() diffs
 * the team's sites and members before and after the update against the
 * database. Regression: the diff once read a stale, already-loaded Doctrine
 * collection.
 */
class TeamUpdateSitePermissionsTest extends DbTestCase
{
    private TeamRoleRepresentation $managerRole;

    private TeamRoleRepresentation $viewerRole;

    private TeamRepresentation $team;

    /**
     * @var User[]
     */
    private array $members;

    /**
     * @var array<int, TeamRoleRepresentation>
     */
    private array $memberRoles;

    public function setUp(): void
    {
        parent::setUp();
        $this->managerRole = $this->createTeamRole(TeamRolePermissions::ALL);
        $this->viewerRole = $this->createTeamRole(TeamRolePermissions::NONE);
        $this->team = $this->createTeam();
        $this->members = [$this->createUser('site_admin'), $this->createUser('site_admin')];
        $this->memberRoles = [];
        foreach ($this->members as $user) {
            $this->addUserToTeam($user, $this->team, $this->managerRole);
            $this->memberRoles[$user->getId()] = $this->managerRole;
        }
    }

    public function testAddingSiteGrantsEveryMemberTheirRoleOnIt(): void
    {
        $site = $this->createSite();
        $this->assertSame([], $this->sitePermissionRoles($this->memberIds(), $site->id()));

        $this->submitTeamForm($this->team, [$site->id()], $this->memberRoles);

        $expected = array_fill_keys($this->memberIds(), 'admin');
        $this->assertSame($expected, $this->sitePermissionRoles($this->memberIds(), $site->id()));
    }

    /**
     * Resending the unchanged member list with a site change keeps every
     * membership.
     */
    public function testAddingSiteKeepsEveryMembership(): void
    {
        $site = $this->createSite();

        $this->submitTeamForm($this->team, [$site->id()], $this->memberRoles);

        $memberships = $this->entityManager()->getRepository(TeamUser::class)
            ->findBy(['team' => $this->team->id()]);
        $this->assertCount(count($this->members), $memberships);
    }

    public function testRemovingSiteRevokesThePermissionsItGranted(): void
    {
        $site = $this->createSite();
        $this->submitTeamForm($this->team, [$site->id()], $this->memberRoles);

        $this->submitTeamForm($this->team, [], $this->memberRoles);

        $this->assertSame([], $this->sitePermissionRoles($this->memberIds(), $site->id()));
    }

    public function testAddingMemberGrantsTheirRoleOnTheTeamSites(): void
    {
        $site = $this->createSite();
        $this->submitTeamForm($this->team, [$site->id()], $this->memberRoles);
        $newMember = $this->createUser('site_admin');

        $this->submitTeamForm($this->team, [$site->id()], $this->memberRoles + [$newMember->getId() => $this->viewerRole]);

        $this->assertSame([$newMember->getId() => 'viewer'], $this->sitePermissionRoles([$newMember->getId()], $site->id()));
    }

    public function testAddingMemberLeavesExistingMembersPermissions(): void
    {
        $site = $this->createSite();
        $this->submitTeamForm($this->team, [$site->id()], $this->memberRoles);
        $newMember = $this->createUser('site_admin');

        $this->submitTeamForm($this->team, [$site->id()], $this->memberRoles + [$newMember->getId() => $this->viewerRole]);

        $this->assertCount(count($this->members), $this->sitePermissionRoles($this->memberIds(), $site->id()));
    }

    public function testRemovingMemberRevokesThePermissionTheTeamGranted(): void
    {
        $site = $this->createSite();
        $newMember = $this->createUser('site_admin');
        $this->submitTeamForm($this->team, [$site->id()], $this->memberRoles + [$newMember->getId() => $this->viewerRole]);

        $this->submitTeamForm($this->team, [$site->id()], $this->memberRoles);

        $this->assertSame([], $this->sitePermissionRoles([$newMember->getId()], $site->id()));
    }

    /**
     * @return int[]
     */
    private function memberIds(): array
    {
        return array_keys($this->memberRoles);
    }
}
