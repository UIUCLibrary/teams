<?php
namespace TeamsTest\Http;

use Symfony\Component\DomCrawler\Crawler;
use TeamsTest\HttpControllerTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Pins the three team-selector view hooks: the browse-page change-team form,
 * the advanced-search selector and the admin nav selector.
 *
 * Resolving the current team never writes a current_rank (ADR-018). The
 * current team is derived: with no membership ranked, the first-joined team
 * is shown, and the same team searches filter by, while the database keeps
 * every membership at rank 0.
 */
class TeamSelectorHooksTest extends HttpControllerTestCase
{
    public function testBrowseSelectorShowsFirstJoinedTeamWithoutMarkingItCurrent(): void
    {
        [$user, $firstTeam] = $this->memberWithTwoTeams();

        $this->dispatch('/admin/item');

        $this->assertResponseStatusCode(200);
        $selected = $this->selectedOption('#change_team #team_options');
        $this->assertSame((string) $firstTeam->id(), $selected->attr('value'));
        $this->assertSame($firstTeam->name(), trim($selected->text()));
        $this->assertSame(0, $this->currentMembershipCount($user->getId()));
    }

    /**
     * The advanced-search partial searches the team API, which core ACL denies
     * editors, so this uses a global admin member to reach the selector hook.
     * The editor failure is pinned by
     * testKnownBugEditorAdvancedSearchFailsBeforeSelectorRuns.
     */
    public function testAdvancedSearchSelectorSelectsFirstJoinedTeamWithoutWriting(): void
    {
        [$user, $firstTeam] = $this->memberWithTwoTeams(false, 'global_admin');

        $this->dispatch('/admin/item/search');

        $this->assertResponseStatusCode(200);
        $selected = $this->selectedOption('#teams #team_options');
        $this->assertSame((string) $firstTeam->id(), $selected->attr('value'));
        $this->assertSame($firstTeam->name(), trim($selected->text()));
        $this->assertStringNotContainsString('Current Team is Null', $this->getResponse()->getContent());
        $this->assertSame(0, $this->currentMembershipCount($user->getId()));
    }

    /**
     * Known bug: view/teams/partial/advanced-search searches the team API
     * before triggering the selector hook, and core ACL denies editors that
     * search, so the page fails before the selector renders.
     */
    public function testKnownBugEditorAdvancedSearchFailsBeforeSelectorRuns(): void
    {
        $this->memberWithTwoTeams();

        $this->dispatch('/admin/item/search');

        $this->assertResponseStatusCode(500);
    }

    public function testNavSelectorShowsFirstJoinedTeamWithoutWriting(): void
    {
        [$user, $firstTeam] = $this->memberWithTwoTeams();

        $this->dispatch('/admin/item');

        $this->assertResponseStatusCode(200);
        $content = $this->getResponse()->getContent();
        $this->assertStringContainsString('teamName = "' . $firstTeam->name() . '"', $content);
        $this->assertStringNotContainsString('No Team Assigned', $content);
        $this->assertSame(0, $this->currentMembershipCount($user->getId()));
    }

    public function testBrowseSelectorShowsCurrentTeam(): void
    {
        [$user, , $currentTeam] = $this->memberWithTwoTeams(true);

        $this->dispatch('/admin/item');

        $this->assertResponseStatusCode(200);
        $selected = $this->selectedOption('#change_team #team_options');
        $this->assertSame((string) $currentTeam->id(), $selected->attr('value'));
        $this->assertSame($currentTeam->name(), trim($selected->text()));
        $this->assertSame(1, $this->currentMembershipCount($user->getId()));
    }

    public function testAdvancedSearchSelectorShowsCurrentTeam(): void
    {
        [, , $currentTeam] = $this->memberWithTwoTeams(true, 'global_admin');

        $this->dispatch('/admin/item/search');

        $this->assertResponseStatusCode(200);
        $selected = $this->selectedOption('#teams #team_options');
        $this->assertSame((string) $currentTeam->id(), $selected->attr('value'));
        $this->assertSame($currentTeam->name(), trim($selected->text()));
    }

    public function testNavSelectorShowsCurrentTeam(): void
    {
        [, , $currentTeam] = $this->memberWithTwoTeams(true);

        $this->dispatch('/admin/item');

        $this->assertResponseStatusCode(200);
        $content = $this->getResponse()->getContent();
        $this->assertStringContainsString('teamName = "' . $currentTeam->name() . '"', $content);
        $this->assertStringNotContainsString('No Team Assigned', $content);
    }

    public function testLoggedOutAdminBrowseRedirectsToLoginWithoutHookError(): void
    {
        $this->logout();
        $this->clearEntityManager();

        $this->dispatch('/admin/item');

        $this->assertResponseStatusCode(302);
        $this->assertRedirectTo('/login');
    }

    /**
     * Creates a user who belongs to two teams, signs them in and returns the
     * user and both teams in join order.
     *
     * @param bool $secondIsCurrent Whether the second team is marked current.
     * @param string $coreRole The user's core Omeka role.
     * @return array{0: \Omeka\Entity\User, 1: \Teams\Api\Representation\TeamRepresentation, 2: \Teams\Api\Representation\TeamRepresentation}
     */
    private function memberWithTwoTeams(bool $secondIsCurrent = false, string $coreRole = 'editor'): array
    {
        $firstTeam = $this->createTeam();
        $secondTeam = $this->createTeam();
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $user = $this->createUser($coreRole);
        $this->addUserToTeam($user, $firstTeam, $role);
        $this->addUserToTeam($user, $secondTeam, $role, $secondIsCurrent);
        $this->clearEntityManager();
        $this->login($user);
        return [$user, $firstTeam, $secondTeam];
    }

    /**
     * Returns the selected option of the team selector matching the given
     * container selector.
     *
     * @param string $selector CSS selector for the select element.
     * @return Crawler
     */
    private function selectedOption(string $selector): Crawler
    {
        $crawler = new Crawler($this->getResponse()->getContent());
        $selected = $crawler->filter($selector . ' option[selected]');
        $this->assertCount(1, $selected);
        return $selected->first();
    }

    /**
     * Counts the user's team_user rows ranked above the default rank, read
     * back from the database.
     *
     * @param int $userId
     * @return int
     */
    private function currentMembershipCount(int $userId): int
    {
        $this->clearEntityManager();
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team_user WHERE user_id = ? AND current_rank > 0',
            [$userId]
        );
    }
}
