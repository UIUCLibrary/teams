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
 * Set TEAMS_DUMP_QUERIES=1 to print each measured query to stderr.
 *
 * @group query-count
 */
class QueryCountTest extends DbTestCase
{
    private const ITEMS = 20;

    /**
     * Ceilings at ITEMS items per team.
     *
     * The site-sync paths cost the same at any number of items, since the
     * core projection is set-based (they were 157 and 158 when they synced
     * item by item). Counts include transaction statements: every API write
     * is one transaction, and each Doctrine flush inside it a savepoint, so
     * an extra flush per item still shows up here. Item create rose from 11
     * to 19 with the projection: 2 set-based reads and 6 transaction
     * statements. It rose again to 24 when the join write started going
     * through the team-resource API adapter inside the item create: about
     * 5 extra queries, measured 24.
     */
    private const CEILINGS = [
        'item_search_as_team_member' => 4,
        'site_update_adds_team' => 29,
        'team_update_adds_site' => 25,
        'item_create_with_team' => 24,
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
        if (getenv('TEAMS_DUMP_QUERIES')) {
            foreach ($logger->queries as $query) {
                fwrite(STDERR, preg_replace('/\s+/', ' ', substr($query['sql'], 0, 150)) . "\n");
            }
            fwrite(STDERR, '--- ' . count($logger->queries) . "\n");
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
        $count = $this->siteUpdateAddingTeam(self::ITEMS);

        $this->assertWithinCeiling('site_update_adds_team', $count);
        $this->assertSame($this->siteUpdateAddingTeam(2), $count, 'The query count must not grow with the number of items.');
    }

    public function testTeamUpdateAddingSiteSyncsItemSites(): void
    {
        $count = $this->teamUpdateAddingSite(self::ITEMS);

        $this->assertWithinCeiling('team_update_adds_site', $count);
        $this->assertSame($this->teamUpdateAddingSite(2), $count, 'The query count must not grow with the number of items.');
    }

    private function siteUpdateAddingTeam(int $items): int
    {
        $team = $this->createTeam();
        $this->createTeamItems($team->id(), $items);
        $site = $this->createSite();
        $this->clearEntityManager();

        return $this->countQueries(function () use ($site, $team) {
            $this->api()->update('sites', $site->id(), ['team' => [$team->id()]], [], ['isPartial' => true]);
        });
    }

    private function teamUpdateAddingSite(int $items): int
    {
        $team = $this->createTeam();
        $this->createTeamItems($team->id(), $items);
        $site = $this->createSite();
        $this->clearEntityManager();

        return $this->countQueries(function () use ($site, $team) {
            $this->api()->update('team', $team->id(), [
                'o:name' => $team->name(),
                'o:description' => $team->description(),
                'o:team_users' => [],
                'o:team_sites' => [$site->id()],
            ]);
        });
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
