<?php
namespace TeamsTest\Http;

use Laminas\Session\Container;
use Omeka\Mvc\Controller\Plugin\Messenger;
use Teams\Service\TeamContext;
use TeamsTest\HttpControllerTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * The team selector shown on admin browse pages, and the action it posts to.
 */
class CurrentTeamTest extends HttpControllerTestCase
{
    public function testTeamSelectorEscapesTheReturnUrl(): void
    {
        $this->dispatch('/admin/item?sort_by="><script>alert(1)</script>');

        $this->assertResponseStatusCode(200);
        $content = $this->getResponse()->getContent();
        $this->assertStringNotContainsString('"><script>alert(1)</script>', $content);
        $this->assertQuery('#change_team input[name="return_url"]');
    }

    public function testChangingTeamRedirectsToLocalReturnUrl(): void
    {
        $team = $this->createTeam();
        $this->addUserToTeam($this->currentUser(), $team, $this->createTeamRole(TeamRolePermissions::ALL));

        $this->postCurrentTeam($team->id(), '/admin/item?page=2');

        $this->assertRedirectTo('/admin/item?page=2');
    }

    /**
     * @dataProvider externalReturnUrls
     */
    public function testChangingTeamNeverRedirectsOffSite(string $returnUrl): void
    {
        $team = $this->createTeam();
        $this->addUserToTeam($this->currentUser(), $team, $this->createTeamRole(TeamRolePermissions::ALL));

        $this->postCurrentTeam($team->id(), $returnUrl);

        $this->assertRedirectTo('/admin');
    }

    public function externalReturnUrls(): array
    {
        return [
            'absolute url' => ['https://evil.example.com/'],
            'protocol-relative url' => ['//evil.example.com/'],
            'backslash trick' => ['/\\evil.example.com/'],
            'javascript scheme' => ['javascript:alert(1)'],
            'empty' => [''],
        ];
    }

    public function testChangingTeamMakesItCurrentAndUpdatesDefaultItemSites(): void
    {
        [$user, $teamA, $teamB, $siteB] = $this->memberInTwoTeams();

        $this->login($user);
        $this->postCurrentTeam($teamB->id(), '/admin/item');

        $this->assertRedirectTo('/admin/item');
        $this->clearEntityManager();
        $this->assertSame((int) $teamB->id(), $this->getServiceLocator()->get(TeamContext::class)->currentTeamId());
        $userSettings = $this->getServiceLocator()->get('Omeka\Settings\User');
        $this->assertSame(
            [(int) $siteB->id()],
            array_map('intval', (array) $userSettings->get('default_item_sites', [], $user->getId()))
        );
    }

    public function testChangingToANonMemberTeamReportsErrorAndKeepsCurrentTeam(): void
    {
        [$user, $teamA, $teamB] = $this->memberInTwoTeams();
        $teamC = $this->createTeam();

        $this->login($user);
        $this->postCurrentTeam($teamC->id(), '/admin/item');

        $this->assertRedirectTo('/admin/item');
        $this->clearEntityManager();
        $this->assertSame((int) $teamA->id(), $this->getServiceLocator()->get(TeamContext::class)->currentTeamId());
        $container = new Container('OmekaMessenger');
        $errors = $container->messages[Messenger::ERROR] ?? [];
        $this->assertContains('Team not found', $errors);
    }

    /**
     * Creates two teams with a site each and a site_admin user joined to both,
     * team A first (so it is the derived current team).
     *
     * @return array{0: \Omeka\Entity\User, 1: \Teams\Api\Representation\TeamRepresentation, 2: \Teams\Api\Representation\TeamRepresentation, 3: \Omeka\Api\Representation\SiteRepresentation}
     */
    private function memberInTwoTeams(): array
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $this->createSite([$teamA->id()]);
        $siteB = $this->createSite([$teamB->id()]);
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        // site_admin, not editor: the ACL only allows Teams\Controller\Index
        // for the currentTeam privilege, so editors are denied on this
        // Update controller action (pre-existing gap, outside this WP).
        $user = $this->createUser('site_admin');
        $this->addUserToTeam($user, $teamA, $role);
        $this->addUserToTeam($user, $teamB, $role);
        return [$user, $teamA, $teamB, $siteB];
    }

    private function postCurrentTeam(int $teamId, string $returnUrl): void
    {
        $this->dispatch('/admin/teams/current', 'POST', [
            'team_id' => $teamId,
            'return_url' => $returnUrl,
        ]);
    }
}
