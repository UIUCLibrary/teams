<?php
namespace TeamsTest\Db;

use Doctrine\DBAL\Logging\DebugStack;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Performance baseline: SQL query counts for operations whose cost grows
 * with the number of resources in a team.
 *
 * Query counts are deterministic for a given fixture, so they make a stable,
 * CI-enforced guard against N+1 regressions. Each ceiling is the count
 * measured when it was introduced; lower it when an optimisation lands, and
 * raise it only with a justification in the commit message. Ceilings are
 * calibrated to the supported Omeka S version; other versions may differ.
 *
 * @group query-count
 */
class QueryCountTest extends DbTestCase
{
    private const ITEMS = 20;

    /**
     * Ceilings at ITEMS items per team, measured on refactor/v5 in Phase 0.
     *
     * Both site-sync paths currently cost 7 queries per item plus 17-18
     * fixed (52 and 53 at 5 items), i.e. they are N+1 in the team's items.
     */
    private const CEILINGS = [
        'item_search_as_team_member' => 4,
        'site_update_adds_team' => 157,
        'team_update_adds_site' => 158,
        'item_create_with_team' => 11,
    ];

    /**
     * Runs a callable and returns how many SQL queries it executed.
     *
     * @param callable $operation
     * @return int
     */
    private function countQueries(callable $operation): int
    {
        // A real request has already loaded the settings while bootstrapping.
        $this->getServiceLocator()->get('Omeka\Settings')->get('teams_filter_bypass_roles');
        $configuration = $this->connection()->getConfiguration();
        $previous = $configuration->getSQLLogger();
        $logger = new DebugStack();
        $configuration->setSQLLogger($logger);
        try {
            $operation();
        } finally {
            $configuration->setSQLLogger($previous);
        }
        return count($logger->queries);
    }

    /**
     * Creates items belonging to the given team, as the current user.
     *
     * @param int $teamId
     * @param int $count
     * @return int[] Item ids.
     */
    private function createTeamItems(int $teamId, int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = $this->api()->create('items', ['team' => [$teamId]])->getContent()->id();
        }
        return $ids;
    }

    private function assertWithinCeiling(string $name, int $count): void
    {
        $ceiling = self::CEILINGS[$name];
        $this->assertLessThanOrEqual(
            $ceiling,
            $count,
            sprintf('%s ran %d queries; ceiling is %d', $name, $count, $ceiling)
        );
    }

    public function testItemSearchAsTeamMember(): void
    {
        $team = $this->createTeam();
        $otherTeam = $this->createTeam();
        $this->createTeamItems($team->id(), self::ITEMS);
        $this->createTeamItems($otherTeam->id(), self::ITEMS);
        $editor = $this->createUser('editor');
        $this->addUserToTeam($editor, $team, $this->createTeamRole(TeamRolePermissions::ALL), true);
        $this->login($editor);
        $this->clearEntityManager();

        $count = $this->countQueries(function () {
            $this->api()->search('items', []);
        });

        $this->assertWithinCeiling('item_search_as_team_member', $count);
    }

    public function testSiteUpdateAddingTeamSyncsItemSites(): void
    {
        $team = $this->createTeam();
        $this->createTeamItems($team->id(), self::ITEMS);
        $site = $this->createSite();
        $this->clearEntityManager();

        $count = $this->countQueries(function () use ($site, $team) {
            $this->api()->update('sites', $site->id(), ['team' => [$team->id()]], [], ['isPartial' => true]);
        });

        $this->assertWithinCeiling('site_update_adds_team', $count);
    }

    public function testTeamUpdateAddingSiteSyncsItemSites(): void
    {
        $team = $this->createTeam();
        $this->createTeamItems($team->id(), self::ITEMS);
        $site = $this->createSite();
        $this->clearEntityManager();

        $count = $this->countQueries(function () use ($site, $team) {
            $this->api()->update('team', $team->id(), [
                'o:name' => $team->name(),
                'o:description' => $team->description(),
                'o:team_users' => [],
                'o:team_sites' => [$site->id()],
            ]);
        });

        $this->assertWithinCeiling('team_update_adds_site', $count);
    }

    public function testItemCreateWithTeam(): void
    {
        $team = $this->createTeam();
        $this->clearEntityManager();

        $count = $this->countQueries(function () use ($team) {
            $this->api()->create('items', ['team' => [$team->id()]]);
        });

        $this->assertWithinCeiling('item_create_with_team', $count);
    }
}
