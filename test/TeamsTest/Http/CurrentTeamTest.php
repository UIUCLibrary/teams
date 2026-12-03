<?php
namespace TeamsTest\Http;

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

    private function postCurrentTeam(int $teamId, string $returnUrl): void
    {
        $this->dispatch('/admin/teams/current', 'POST', [
            'team_id' => $teamId,
            'return_url' => $returnUrl,
        ]);
    }
}
