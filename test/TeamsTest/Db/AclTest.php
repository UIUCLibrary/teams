<?php
namespace TeamsTest\Db;

use Omeka\Api\Exception\PermissionDeniedException;
use Omeka\Api\Representation\ItemSetRepresentation;
use Teams\Api\Representation\TeamRepresentation;
use Teams\Api\Representation\TeamRoleRepresentation;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Team roles gate the create/update permissions of core Omeka roles.
 *
 * Teams is a gate in front of core, not a source of new grants: a user needs
 * the ability both from their current team's role and from their core Omeka
 * role. For every core role that can update item sets at all, the team grant
 * is honoured and its absence denies, whatever the core role.
 */
class AclTest extends DbTestCase
{
    private TeamRoleRepresentation $managerRole;

    private TeamRoleRepresentation $viewerRole;

    private TeamRepresentation $team;

    private ItemSetRepresentation $itemSet;

    public function setUp(): void
    {
        parent::setUp();
        $this->managerRole = $this->createTeamRole(TeamRolePermissions::ALL);
        $this->viewerRole = $this->createTeamRole(TeamRolePermissions::NONE);
        $this->team = $this->createTeam();
        $this->itemSet = $this->api()->create('item_sets', [
            'o:is_public' => false,
            'add_team' => [$this->team->id()],
        ])->getContent();
        $this->clearEntityManager();
    }

    /**
     * @return array<string, array{string}>
     */
    public function coreRolesThatCanUpdateItemSets(): array
    {
        return [
            'editor' => ['editor'],
            'site_admin' => ['site_admin'],
        ];
    }

    /**
     * @dataProvider coreRolesThatCanUpdateItemSets
     */
    public function testCurrentManagerOfItemSetTeamCanUpdateIt(string $coreRole): void
    {
        $this->loginAsCurrentTeamMember($coreRole, $this->team, $this->managerRole);

        $this->assertTrue($this->publishItemSet()->isPublic());
    }

    /**
     * @dataProvider coreRolesThatCanUpdateItemSets
     */
    public function testMemberWhoseTeamRoleCannotModifyResourcesCannotUpdateItemSet(string $coreRole): void
    {
        $this->loginAsCurrentTeamMember($coreRole, $this->team, $this->viewerRole);

        $this->expectException(PermissionDeniedException::class);
        $this->publishItemSet();
    }

    /**
     * @dataProvider coreRolesThatCanUpdateItemSets
     */
    public function testManagerOfUnrelatedTeamCannotUpdateItemSet(string $coreRole): void
    {
        $this->loginAsCurrentTeamMember($coreRole, $this->createTeam(), $this->managerRole);

        $this->expectException(PermissionDeniedException::class);
        $this->publishItemSet();
    }

    /**
     * @dataProvider coreRolesThatCanUpdateItemSets
     */
    public function testUserWithNoCurrentTeamCannotUpdateItemSet(string $coreRole): void
    {
        $this->login($this->createUser($coreRole));
        $this->clearEntityManager();

        $this->expectException(PermissionDeniedException::class);
        $this->publishItemSet();
    }

    /**
     * Core never lets researchers create item sets, so a team role granting
     * every item permission does not either.
     */
    public function testResearcherWhoManagesTeamCannotCreateItemSet(): void
    {
        $this->loginAsCurrentTeamMember('researcher', $this->team, $this->managerRole);

        $this->expectException(PermissionDeniedException::class);
        $this->api()->create('item_sets', ['add_team' => [$this->team->id()]]);
    }

    /**
     * Both the team role and the editor core role permit creating item sets.
     */
    public function testEditorWhoManagesTeamCanCreateItemSet(): void
    {
        $this->loginAsCurrentTeamMember('editor', $this->team, $this->managerRole);

        $itemSet = $this->api()->create('item_sets', ['add_team' => [$this->team->id()]])->getContent();

        $this->assertInstanceOf(ItemSetRepresentation::class, $itemSet);
    }

    /**
     * Creates a user with the core role whose current team is $team, and
     * authenticates as them.
     */
    private function loginAsCurrentTeamMember(string $coreRole, TeamRepresentation $team, TeamRoleRepresentation $teamRole): void
    {
        $user = $this->createUser($coreRole);
        $this->addUserToTeam($user, $team, $teamRole, true);
        $this->login($user);
        $this->clearEntityManager();
    }

    private function publishItemSet(): ItemSetRepresentation
    {
        return $this->api()
            ->update('item_sets', $this->itemSet->id(), ['o:is_public' => true], [], ['isPartial' => true])
            ->getContent();
    }
}
