<?php
namespace TeamsTest\Http;

use Symfony\Component\DomCrawler\Crawler;
use TeamsTest\HttpControllerTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Pins the current behaviour of the Teams module on public site pages.
 *
 * Public site requests (/s/<slug>/item and /s/<slug>/page/<slug>) carry
 * __SITE__, and the Teams filter is skipped for them. Within that, the one
 * Teams-aware behaviour on these pages is the list-of-sites block: for
 * logged-in visitors it restricts to sites sharing a team with the current
 * site, while anonymous visitors see every site (minus the current one).
 */
class SiteVisibilityTest extends HttpControllerTestCase
{
    public function testLoggedOutVisitorSeesBothTeamItemsOnPublicSiteBrowse(): void
    {
        $fixture = $this->createSiteWithTwoTeamItems();

        $this->logout();
        $this->clearEntityManager();

        $this->dispatch('/s/' . $fixture['site']->slug() . '/item');

        $this->assertResponseStatusCode(200);
        $content = $this->getResponse()->getContent();
        $this->assertStringContainsString('Browse item A', $content);
        $this->assertStringContainsString('Browse item B', $content);
    }

    public function testTeamBEditorSeesBothTeamItemsOnPublicSiteBrowse(): void
    {
        $fixture = $this->createSiteWithTwoTeamItems();

        $user = $this->createUser('editor');
        $this->addUserToTeam($user, $fixture['teamB'], $this->createTeamRole(TeamRolePermissions::ALL), true);
        $this->login($user);
        $this->clearEntityManager();

        $this->dispatch('/s/' . $fixture['site']->slug() . '/item');

        $this->assertResponseStatusCode(200);
        $content = $this->getResponse()->getContent();
        $this->assertStringContainsString('Browse item A', $content);
        $this->assertStringContainsString('Browse item B', $content);
    }

    public function testLoggedInUserSeesOnlySitesSharingATeamWithCurrentSite(): void
    {
        $fixture = $this->createFourTeamSites();

        $this->login($this->createUser('editor'));
        $this->clearEntityManager();

        $this->dispatch($this->listOfSitesUrl($fixture));

        $this->assertResponseStatusCode(200);
        $titles = $this->listedSiteTitles();
        $this->assertContains($fixture['shared']->title(), $titles);
        $this->assertContains($fixture['both']->title(), $titles);
        $this->assertNotContains($fixture['none']->title(), $titles);
        $this->assertNotContains($fixture['other']->title(), $titles);
        $this->assertNotContains($fixture['current']->title(), $titles);
    }

    public function testLoggedOutVisitorSeesEverySiteInListOfSitesBlock(): void
    {
        $fixture = $this->createFourTeamSites();

        $this->logout();
        $this->clearEntityManager();

        $this->dispatch($this->listOfSitesUrl($fixture));

        $this->assertResponseStatusCode(200);
        $titles = $this->listedSiteTitles();
        $this->assertContains($fixture['shared']->title(), $titles);
        $this->assertContains($fixture['both']->title(), $titles);
        $this->assertContains($fixture['other']->title(), $titles);
        $this->assertContains($fixture['none']->title(), $titles);
        $this->assertNotContains($fixture['current']->title(), $titles);
    }

    /**
     * Creates a public site shared by teams A and B, with one team-scoped
     * item per team. Both items are public.
     *
     * @return array{site: \Omeka\Api\Representation\SiteRepresentation, itemA: \Omeka\Api\Representation\ItemRepresentation, itemB: \Omeka\Api\Representation\ItemRepresentation, teamA: \Teams\Api\Representation\TeamRepresentation, teamB: \Teams\Api\Representation\TeamRepresentation}
     */
    private function createSiteWithTwoTeamItems(): array
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $site = $this->createSite([$teamA->id(), $teamB->id()], null, true);
        $itemA = $this->createItem([$teamA->id()], 'Browse item A');
        $itemB = $this->createItem([$teamB->id()], 'Browse item B');

        return ['site' => $site, 'itemA' => $itemA, 'itemB' => $itemB, 'teamA' => $teamA, 'teamB' => $teamB];
    }

    /**
     * Creates a current site (team A only) with a list-of-sites page, plus one
     * site per combination of team A and team B (shared, both, other, none).
     *
     * @return array{current: \Omeka\Api\Representation\SiteRepresentation, shared: \Omeka\Api\Representation\SiteRepresentation, both: \Omeka\Api\Representation\SiteRepresentation, other: \Omeka\Api\Representation\SiteRepresentation, none: \Omeka\Api\Representation\SiteRepresentation, pageSlug: string}
     */
    private function createFourTeamSites(): array
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $current = $this->createSite([$teamA->id()], null, true);
        $shared = $this->createSite([$teamA->id()], null, true);
        $both = $this->createSite([$teamA->id(), $teamB->id()], null, true);
        $other = $this->createSite([$teamB->id()], null, true);
        $none = $this->createSite([], null, true);
        $page = $this->api()->create('site_pages', [
            'o:site' => ['o:id' => $current->id()],
            'o:title' => 'Site list page',
            'o:block' => [['o:layout' => 'listOfSites', 'o:data' => ['exclude_current' => true]]],
        ])->getContent();

        return [
            'current' => $current,
            'shared' => $shared,
            'both' => $both,
            'other' => $other,
            'none' => $none,
            'pageSlug' => $page->slug(),
        ];
    }

    /**
     * @param array{current: \Omeka\Api\Representation\SiteRepresentation, pageSlug: string} $fixture
     */
    private function listOfSitesUrl(array $fixture): string
    {
        return '/s/' . $fixture['current']->slug() . '/page/' . $fixture['pageSlug'];
    }

    /**
     * Titles of the sites rendered by the list-of-sites block.
     *
     * @return string[]
     */
    private function listedSiteTitles(): array
    {
        $crawler = new Crawler($this->getResponse()->getContent());
        return $crawler->filter('.list-of-sites .site a.site-link')->each(function ($link) {
            return $link->text();
        });
    }
}
