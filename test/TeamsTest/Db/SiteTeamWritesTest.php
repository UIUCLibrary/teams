<?php
namespace TeamsTest\Db;

use Omeka\Entity\User;
use Teams\Api\Representation\TeamRepresentation;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Characterises the Teams writes that fire when a site is saved.
 *
 * Pins current behaviour of the siteCreate, siteCreateAutoAssignValue and
 * siteUpdate listeners (Module.php): whether creating a site turns team
 * membership into team_site rows plus site permissions, how the
 * assign_new_items checkbox is force-disabled, and how an update's team
 * selection is diffed against the site's current teams.
 */
class SiteTeamWritesTest extends DbTestCase
{
    /**
     * @var TeamRepresentation
     */
    private $teamA;

    /**
     * @var TeamRepresentation
     */
    private $teamB;

    /**
     * @var User
     */
    private $member;

    public function setUp(): void
    {
        parent::setUp();
        $this->teamA = $this->createTeam('SiteTeamWrites A');
        $this->teamB = $this->createTeam('SiteTeamWrites B');
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $this->member = $this->createUser('site_admin');
        $this->addUserToTeam($this->member, $this->teamA, $role);
    }

    public function testCreateWithTeamCreatesTeamSiteRowAndSitePermissionsForMembers(): void
    {
        $site = $this->createSite([$this->teamA->id()]);

        $this->clearEntityManager();

        $this->assertSame(1, $this->countTeamSites($site->id(), $this->teamA->id()));
        $this->assertSame(
            [$this->member->getId() => 'admin'],
            $this->sitePermissionRoles([$this->member->getId()], $site->id())
        );
    }

    public function testCreateForcesAssignNewItemsFalse(): void
    {
        $site = $this->api()->create('sites', [
            'o:title' => 'Characterisation create',
            'o:slug' => 'site-team-writes-create-force',
            'o:theme' => 'default',
            'o:is_public' => false,
            'o:assign_new_items' => true,
        ])->getContent();

        $this->assertFalse($site->assignNewItems());
    }

    public function testUpdateForcesAssignNewItemsFalse(): void
    {
        $site = $this->createSite();

        $updated = $this->api()->update('sites', $site->id(), [
            'o:title' => $site->title(),
            'o:slug' => $site->slug(),
            'o:theme' => 'default',
            'o:is_public' => false,
            'o:assign_new_items' => true,
        ])->getContent();

        $this->assertFalse($updated->assignNewItems());
    }

    public function testUpdateAddsNewTeamAndKeepsExistingTeam(): void
    {
        $site = $this->createSite([$this->teamA->id()]);

        $this->submitSiteForm($site, [$this->teamA->id(), $this->teamB->id()]);

        $this->assertSame(1, $this->countTeamSites($site->id(), $this->teamA->id()));
        $this->assertSame(1, $this->countTeamSites($site->id(), $this->teamB->id()));
    }

    private function countTeamSites(int $siteId, int $teamId): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team_site WHERE site_id = ? AND team_id = ?',
            [$siteId, $teamId]
        );
    }
}
