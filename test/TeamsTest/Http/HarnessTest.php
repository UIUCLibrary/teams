<?php
namespace TeamsTest\Http;

use TeamsTest\HttpControllerTestCase;

/**
 * Verifies the HTTP test harness itself: Teams routes dispatch for the admin.
 */
class HarnessTest extends HttpControllerTestCase
{
    public function testAdminCanBrowseTeams(): void
    {
        $this->dispatch('/admin/teams');

        $this->assertResponseStatusCode(200);
        $this->assertControllerName('Teams\Controller\Index');
    }

    public function testFixturesAreVisibleToDispatchedRequests(): void
    {
        $team = $this->createTeam('Visible Fixture Team');

        $this->dispatch('/admin/teams/all');

        $this->assertResponseStatusCode(200);
        $this->assertStringContainsString($team->name(), $this->getResponse()->getContent());
    }
}
