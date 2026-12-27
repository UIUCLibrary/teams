<?php
namespace TeamsTest\Unit\Service;

use Doctrine\DBAL\Connection;
use Omeka\Api\Manager as ApiManager;
use Omeka\Test\TestCase;
use Teams\Entity\Team;
use Teams\Service\TeamUserService;

/**
 * Unit tests for the team user service: the derived current team, the
 * membership diff, the personal team lookup and creation, all with a
 * mocked API manager and connection.
 */
class TeamUserServiceTest extends TestCase
{
    /**
     * Builds the service over mocked collaborators.
     *
     * @param ApiManager $api
     * @param Connection $connection
     * @return TeamUserService
     */
    private function service(ApiManager $api, Connection $connection): TeamUserService
    {
        return new TeamUserService($api, $connection);
    }

    /**
     * Builds a connection mock whose fetchOne answers by SQL shape:
     * the derived-current query returns $currentTeamId (false maps to
     * no row), the membership check returns $isMember ? 1 : false, and
     * the personal-team lookup returns $personalTeamId (false maps to
     * no row).
     *
     * @param string|int|false $currentTeamId
     * @param bool $isMember
     * @param string|int|false $personalTeamId
     * @return Connection&\PHPUnit\Framework\MockObject\MockObject
     */
    private function connection($currentTeamId, bool $isMember = false, $personalTeamId = false): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(
            function (string $sql) use ($currentTeamId, $isMember, $personalTeamId) {
                if (str_contains($sql, 'current_rank')) {
                    return $currentTeamId;
                }
                if (str_contains($sql, 'SELECT 1')) {
                    return $isMember ? 1 : false;
                }
                if (str_contains($sql, 'FROM team WHERE name')) {
                    return $personalTeamId;
                }
                $this->fail('Unexpected SQL: ' . $sql);
            }
        );
        return $connection;
    }

    /**
     * Builds a connection mock whose membership query returns the given
     * team_id => role_id rows.
     *
     * @param array<int, int> $memberships
     * @param bool $isMember Whether the membership check finds a row.
     * @return Connection&\PHPUnit\Framework\MockObject\MockObject
     */
    private function connectionWithMemberships(array $memberships, bool $isMember = true): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn(
            array_map(
                function (int $teamId, int $roleId): array {
                    return ['team_id' => $teamId, 'role_id' => $roleId];
                },
                array_keys($memberships),
                array_values($memberships)
            )
        );
        $connection->method('fetchOne')->willReturnCallback(
            function (string $sql) use ($isMember) {
                if (str_contains($sql, 'SELECT 1')) {
                    return $isMember ? 1 : false;
                }
                $this->fail('Unexpected SQL: ' . $sql);
            }
        );
        return $connection;
    }

    public function testCurrentTeamIdReturnsDerivedTeam(): void
    {
        $service = $this->service($this->createMock(ApiManager::class), $this->connection(9));
        $this->assertSame(9, $service->currentTeamId(7));
    }

    public function testCurrentTeamIdWithoutMembershipsReturnsNull(): void
    {
        $service = $this->service($this->createMock(ApiManager::class), $this->connection(false));
        $this->assertNull($service->currentTeamId(7));
    }

    public function testSetCurrentTeamWithoutMembershipMakesNoApiCall(): void
    {
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->never())->method('update');
        $service = $this->service($api, $this->connection(false, false));
        $this->assertFalse($service->setCurrentTeam(7, 3));
    }

    public function testSetCurrentTeamUpdatesMembershipWithCurrentFlag(): void
    {
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->once())
            ->method('update')
            ->with('team-user', ['team' => 3, 'user' => 7], ['o:current' => true]);
        $service = $this->service($api, $this->connection(false, true));
        $this->assertTrue($service->setCurrentTeam(7, 3));
    }

    public function testSetMembershipsComputesDiffWithExactPayloads(): void
    {
        // Existing: team 1 (role 2), team 2 (role 3). Wanted: team 1
        // (role 3, changed), team 3 (role 4, new); team 2 is dropped.
        $seen = [];
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->exactly(1))
            ->method('delete')
            ->willReturnCallback(function (string $resource, array $identifiers) use (&$seen): void {
                $seen[] = ['delete', $resource, $identifiers];
            });
        $api->expects($this->exactly(1))
            ->method('create')
            ->willReturnCallback(function (string $resource, array $content) use (&$seen): void {
                $seen[] = ['create', $resource, $content];
            });
        $api->expects($this->exactly(1))
            ->method('update')
            ->willReturnCallback(function (string $resource, array $identifiers, array $content) use (&$seen): void {
                $seen[] = ['update', $resource, $identifiers, $content];
            });
        $service = $this->service($api, $this->connectionWithMemberships([1 => 2, 2 => 3]));
        $result = $service->setMemberships(7, [1 => 3, 3 => 4]);
        $this->assertSame(['added' => [3], 'removed' => [2], 'updated' => [1]], $result);
        $this->assertSame(
            [
                ['delete', 'team-user', ['team' => 2, 'user' => 7]],
                ['update', 'team-user', ['team' => 1, 'user' => 7], ['role' => 3]],
                ['create', 'team-user', ['team' => 3, 'user' => 7, 'role' => 4]],
            ],
            $seen
        );
    }

    public function testSetMembershipsUnchangedMembershipsMakeNoApiCall(): void
    {
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->never())->method('create');
        $api->expects($this->never())->method('update');
        $api->expects($this->never())->method('delete');
        $service = $this->service($api, $this->connectionWithMemberships([1 => 2, 2 => 3]));
        $result = $service->setMemberships(7, [1 => 2, 2 => 3]);
        $this->assertSame(['added' => [], 'removed' => [], 'updated' => []], $result);
    }

    public function testSetMembershipsEmptyMapRemovesEveryMembership(): void
    {
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->exactly(2))
            ->method('delete')
            ->with('team-user', $this->callback(function (array $identifiers): bool {
                return isset($identifiers['team'], $identifiers['user'])
                    && $identifiers['user'] === 7;
            }));
        $service = $this->service($api, $this->connectionWithMemberships([1 => 2, 2 => 3]));
        $result = $service->setMemberships(7, []);
        $this->assertSame(['added' => [], 'removed' => [1, 2], 'updated' => []], $result);
    }

    public function testSetMembershipsDefaultTeamInMapBecomesCurrent(): void
    {
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->once())
            ->method('update')
            ->with('team-user', ['team' => 2, 'user' => 7], ['o:current' => true]);
        // The memberships are unchanged, so the only write is the
        // current-team update.
        $service = $this->service($api, $this->connectionWithMemberships([1 => 2, 2 => 3], true));
        $service->setMemberships(7, [1 => 2, 2 => 3], 2);
    }

    public function testSetMembershipsDefaultTeamNotInMapMakesNoCurrentUpdate(): void
    {
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->never())->method('update');
        $service = $this->service($api, $this->connectionWithMemberships([1 => 2]));
        $service->setMemberships(7, [1 => 2], 3);
        $service->setMemberships(7, [1 => 2], null);
    }

    public function testSetMembershipsDefaultTeamRemovedFromMapMakesNoCurrentUpdate(): void
    {
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->never())->method('update');
        // Team 2 is dropped from the map, so it can no longer be default.
        $service = $this->service($api, $this->connectionWithMemberships([1 => 2, 2 => 3]));
        $service->setMemberships(7, [1 => 2], 2);
    }

    public function testEnsureCurrentTeamReturnsDerivedTeamWithoutApiCalls(): void
    {
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->never())->method('update');
        $api->expects($this->never())->method('create');
        $service = $this->service($api, $this->connection(9));
        $this->assertSame(9, $service->ensureCurrentTeam(7));
    }

    public function testPersonalTeamReturnsExistingTeamIdWithoutCreating(): void
    {
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->never())->method('create');
        $service = $this->service($api, $this->connection(false, false, 5));
        $this->assertSame(5, $service->personalTeam('alice'));
    }

    public function testPersonalTeamCreatesMissingTeamThroughApi(): void
    {
        $team = $this->createMock(Team::class);
        $team->method('getId')->willReturn(42);
        $response = $this->createMock(\Omeka\Api\Response::class);
        $response->method('getContent')->willReturn($team);
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->once())
            ->method('create')
            ->with(
                'team',
                [
                    'o:name' => "alice's team",
                    'o:description' => 'A team automatically generated for new user alice',
                ]
            )
            ->willReturn($response);
        $service = $this->service($api, $this->connection(false));
        $this->assertSame(42, $service->personalTeam('alice'));
    }
}
