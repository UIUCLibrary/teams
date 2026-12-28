<?php
namespace TeamsTest\Db;

use Omeka\Api\Exception\PermissionDeniedException;
use TeamsTest\DbTestCase;

/**
 * The Teams join API adapters are registered with the ACL assertion, so
 * the team permission table decides who may create, update and delete
 * join rows through the API. An editor with the right flag on their
 * current team's role can write the joins; without it the manager-level
 * ACL denies. Global admins are unaffected (core catch-all), and a user
 * with no membership is denied.
 */
class JoinAdapterAclTest extends DbTestCase
{
    public function testEditorWithCanAddItemsCanCreateTeamResourceJoin(): void
    {
        $team = $this->createTeam();
        $role = $this->createTeamRole(['can_add_items' => 1]);
        $item = $this->createItem();
        $editor = $this->createUser('editor');
        $this->addUserToTeam($editor, $team, $role, true);
        $this->login($editor);
        $this->clearEntityManager();

        $this->api()->create('team-resource', [
            'team' => $team->id(),
            'resource' => $item->id(),
        ]);

        $this->assertSame(1, $this->teamResourceRows($item->id())[$team->id()]);
    }

    public function testEditorWithoutCanAddItemsCannotCreateTeamResourceJoin(): void
    {
        $team = $this->createTeam();
        $role = $this->createTeamRole();
        $item = $this->createItem();
        $editor = $this->createUser('editor');
        $this->addUserToTeam($editor, $team, $role, true);
        $this->login($editor);
        $this->clearEntityManager();

        $this->expectException(PermissionDeniedException::class);
        $this->api()->create('team-resource', [
            'team' => $team->id(),
            'resource' => $item->id(),
        ]);
    }

    public function testEditorWithCanDeleteResourcesCanDeleteTeamResourceJoin(): void
    {
        $team = $this->createTeam();
        $item = $this->createItem();
        $this->api()->create('team-resource', [
            'team' => $team->id(),
            'resource' => $item->id(),
        ]);
        $role = $this->createTeamRole(['can_delete_resources' => 1]);
        $editor = $this->createUser('editor');
        $this->addUserToTeam($editor, $team, $role, true);
        $this->login($editor);
        $this->clearEntityManager();

        $this->api()->delete('team-resource', [], [
            'team' => $team->id(),
            'resource' => $item->id(),
        ]);

        $this->assertSame([], $this->teamResourceRows($item->id()));
    }

    public function testEditorWithoutCanDeleteResourcesCannotDeleteTeamResourceJoin(): void
    {
        $team = $this->createTeam();
        $item = $this->createItem();
        $this->api()->create('team-resource', [
            'team' => $team->id(),
            'resource' => $item->id(),
        ]);
        $role = $this->createTeamRole();
        $editor = $this->createUser('editor');
        $this->addUserToTeam($editor, $team, $role, true);
        $this->login($editor);
        $this->clearEntityManager();

        $this->expectException(PermissionDeniedException::class);
        $this->api()->delete('team-resource', [], [
            'team' => $team->id(),
            'resource' => $item->id(),
        ]);
    }

    public function testEditorWithCanAddItemsCanCreateTeamResourceTemplateJoin(): void
    {
        // The template belongs to another team: creating one without a team
        // key takes the import path, which needs the creator to have a
        // current team (a known bug otherwise).
        $otherTeam = $this->createTeam();
        $template = $this->api()->create('resource_templates', [
            'o:label' => $this->uniqueName('template'),
            'o-module-teams:Team' => [$otherTeam->id()],
        ])->getContent();
        $team = $this->createTeam();
        $role = $this->createTeamRole(['can_add_items' => 1]);
        $editor = $this->createUser('editor');
        $this->addUserToTeam($editor, $team, $role, true);
        $this->login($editor);
        $this->clearEntityManager();

        $this->api()->create('team-resource-template', [
            'team' => $team->id(),
            'resource-template' => $template->id(),
        ]);

        $this->assertSame(
            1,
            (int) $this->connection()->fetchOne(
                'SELECT COUNT(*) FROM team_resource_template WHERE team_id = ? AND resource_template_id = ?',
                [$team->id(), $template->id()]
            )
        );
    }

    public function testEditorWithoutCanAddItemsCannotCreateTeamResourceTemplateJoin(): void
    {
        $otherTeam = $this->createTeam();
        $template = $this->api()->create('resource_templates', [
            'o:label' => $this->uniqueName('template'),
            'o-module-teams:Team' => [$otherTeam->id()],
        ])->getContent();
        $team = $this->createTeam();
        $role = $this->createTeamRole();
        $editor = $this->createUser('editor');
        $this->addUserToTeam($editor, $team, $role, true);
        $this->login($editor);
        $this->clearEntityManager();

        $this->expectException(PermissionDeniedException::class);
        $this->api()->create('team-resource-template', [
            'team' => $team->id(),
            'resource-template' => $template->id(),
        ]);
    }

    public function testEditorWithCanAdministerSitesCanCreateAndDeleteTeamSiteJoin(): void
    {
        $site = $this->createSite();
        $team = $this->createTeam();
        $role = $this->createTeamRole(['can_administer_sites' => 1]);
        $editor = $this->createUser('editor');
        $this->addUserToTeam($editor, $team, $role, true);
        $this->login($editor);
        $this->clearEntityManager();

        $this->api()->create('team-site', [
            'team' => $team->id(),
            'site' => $site->id(),
        ]);
        $this->assertSame(
            1,
            (int) $this->connection()->fetchOne(
                'SELECT COUNT(*) FROM team_site WHERE team_id = ? AND site_id = ?',
                [$team->id(), $site->id()]
            )
        );

        $this->api()->delete('team-site', ['team' => $team->id(), 'site' => $site->id()]);
        $this->assertSame(
            0,
            (int) $this->connection()->fetchOne(
                'SELECT COUNT(*) FROM team_site WHERE team_id = ? AND site_id = ?',
                [$team->id(), $site->id()]
            )
        );
    }

    public function testEditorWithoutCanAdministerSitesCannotCreateTeamSiteJoin(): void
    {
        $site = $this->createSite();
        $team = $this->createTeam();
        $role = $this->createTeamRole();
        $editor = $this->createUser('editor');
        $this->addUserToTeam($editor, $team, $role, true);
        $this->login($editor);
        $this->clearEntityManager();

        $this->expectException(PermissionDeniedException::class);
        $this->api()->create('team-site', [
            'team' => $team->id(),
            'site' => $site->id(),
        ]);
    }

    public function testEditorWithCanAdministerTeamCanCreateTeamUserJoin(): void
    {
        $otherUser = $this->createUser('editor');
        $team = $this->createTeam();
        $role = $this->createTeamRole(['can_administer_team' => 1]);
        $editor = $this->createUser('editor');
        $this->addUserToTeam($editor, $team, $role, true);
        $this->login($editor);
        $this->clearEntityManager();

        $this->api()->create('team-user', [
            'team' => $team->id(),
            'user' => $otherUser->getId(),
            'role' => $role->id(),
        ]);

        $this->assertSame(
            1,
            (int) $this->connection()->fetchOne(
                'SELECT COUNT(*) FROM team_user WHERE team_id = ? AND user_id = ?',
                [$team->id(), $otherUser->getId()]
            )
        );
    }

    public function testEditorWithoutCanAdministerTeamCannotCreateTeamUserJoin(): void
    {
        $otherUser = $this->createUser('editor');
        $team = $this->createTeam();
        $role = $this->createTeamRole();
        $editor = $this->createUser('editor');
        $this->addUserToTeam($editor, $team, $role, true);
        $this->login($editor);
        $this->clearEntityManager();

        $this->expectException(PermissionDeniedException::class);
        $this->api()->create('team-user', [
            'team' => $team->id(),
            'user' => $otherUser->getId(),
            'role' => $role->id(),
        ]);
    }

    public function testGlobalAdminCanStillCreateAndDeleteJoinRows(): void
    {
        $team = $this->createTeam();
        $item = $this->createItem();

        $this->api()->create('team-resource', [
            'team' => $team->id(),
            'resource' => $item->id(),
        ]);
        $this->assertSame(1, $this->teamResourceRows($item->id())[$team->id()]);

        $this->api()->delete('team-resource', [], [
            'team' => $team->id(),
            'resource' => $item->id(),
        ]);
        $this->assertSame([], $this->teamResourceRows($item->id()));
    }

    public function testUserWithNoMembershipCannotCreateJoinRows(): void
    {
        $team = $this->createTeam();
        $item = $this->createItem();
        $this->login($this->createUser('editor'));
        $this->clearEntityManager();

        $this->expectException(PermissionDeniedException::class);
        $this->api()->create('team-resource', [
            'team' => $team->id(),
            'resource' => $item->id(),
        ]);
    }
}
