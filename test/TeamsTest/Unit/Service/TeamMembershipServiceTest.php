<?php
namespace TeamsTest\Unit\Service;

use Doctrine\DBAL\Connection;
use Laminas\Authentication\AuthenticationService;
use Omeka\Api\Exception\PermissionDeniedException;
use Omeka\Api\Manager as ApiManager;
use Omeka\Entity\User;
use Omeka\Mvc\Status;
use Omeka\Test\TestCase;
use Teams\Service\TeamContext;
use Teams\Service\TeamMembershipService;
use Teams\Service\TeamPermissionChecker;

/**
 * Unit tests for the team membership service: request key resolution,
 * per-domain join writes, the media cascade, permission-checked deletes
 * and the set diff.
 */
class TeamMembershipServiceTest extends TestCase
{
    /**
     * Builds a user mock with a fixed id and role.
     *
     * @param string $role
     * @return User&\PHPUnit\Framework\MockObject\MockObject
     */
    private function user(string $role = 'user'): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(7);
        $user->method('getRole')->willReturn($role);
        return $user;
    }

    /**
     * Builds the service over the given collaborators. TeamContext and
     * TeamPermissionChecker are final, so they are built for real on the
     * mocked connection and API manager.
     *
     * @param User|null $user The authenticated user.
     * @param ApiManager $api
     * @param Connection $connection
     * @return TeamMembershipService
     */
    private function service(?User $user, ApiManager $api, Connection $connection): TeamMembershipService
    {
        $auth = $this->createMock(AuthenticationService::class);
        $auth->method('getIdentity')->willReturn($user);
        $context = new TeamContext($auth, $api, $this->createMock(Status::class), $connection);
        return new TeamMembershipService(
            $api,
            $context,
            new TeamPermissionChecker($connection),
            $connection
        );
    }

    /**
     * Builds a role flag row with the given columns set to 1.
     *
     * @param string[] $set Flags to set to 1; the rest are 0.
     * @return array<string, int>
     */
    private function flags(array $set): array
    {
        $all = [
            'can_administer_team',
            'can_administer_sites',
            'can_add_items',
            'can_modify_resources',
            'can_delete_resources',
        ];
        $flags = [];
        foreach ($all as $flag) {
            $flags[$flag] = in_array($flag, $set, true) ? 1 : 0;
        }
        return $flags;
    }

    public function testRequestedTeamIdsFirstPresentKeyWins(): void
    {
        $service = $this->service(null, $this->createMock(ApiManager::class), $this->createMock(Connection::class));
        $content = ['team' => 3, 'add_team' => [4, 5]];
        $this->assertSame([3], $service->requestedTeamIds($content, 'team', 'add_team'));
        $this->assertSame([4, 5], $service->requestedTeamIds($content, 'add_team', 'team'));
    }

    public function testRequestedTeamIdsWrapsScalarId(): void
    {
        $service = $this->service(null, $this->createMock(ApiManager::class), $this->createMock(Connection::class));
        $this->assertSame([7], $service->requestedTeamIds(['team' => '7'], 'team', 'add_team'));
    }

    public function testRequestedTeamIdsKeepsArrayAsIs(): void
    {
        $service = $this->service(null, $this->createMock(ApiManager::class), $this->createMock(Connection::class));
        $this->assertSame([1, 2], $service->requestedTeamIds(['team' => ['1', 2]], 'team'));
    }

    public function testRequestedTeamIdsMissingKeysReturnEmpty(): void
    {
        $service = $this->service(null, $this->createMock(ApiManager::class), $this->createMock(Connection::class));
        $this->assertSame([], $service->requestedTeamIds(['other' => 1], 'team', 'add_team'));
    }

    public function testRequestedTeamIdsExplicitEmptyArrayReturnsEmpty(): void
    {
        $service = $this->service(null, $this->createMock(ApiManager::class), $this->createMock(Connection::class));
        $this->assertSame([], $service->requestedTeamIds(['add_team' => []], 'team', 'add_team'));
    }

    public function testTeamIdsForNewResourceExplicitKeyWinsEvenWhenEmpty(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchOne');
        $service = $this->service($this->user(), $this->createMock(ApiManager::class), $connection);
        $this->assertSame([], $service->teamIdsForNewResource(['add_team' => []], 'team', 'add_team'));
    }

    public function testTeamIdsForNewResourceFallsBackToCurrentTeam(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn('9');
        $service = $this->service($this->user(), $this->createMock(ApiManager::class), $connection);
        $this->assertSame([9], $service->teamIdsForNewResource(['other' => 1], 'team', 'add_team'));
    }

    public function testTeamIdsForNewResourceNoCurrentTeamReturnsEmpty(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(false);
        $service = $this->service($this->user(), $this->createMock(ApiManager::class), $connection);
        $this->assertSame([], $service->teamIdsForNewResource([], 'team', 'add_team'));
    }

    public function testAttachTeamsResourceDomainCreatesOneRowPerTeam(): void
    {
        $seen = [];
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->exactly(2))
            ->method('create')
            ->with('team-resource', $this->callback(function (array $content): bool {
                return isset($content['team'], $content['resource']);
            }))
            ->willReturnCallback(function (string $resource, array $content) use (&$seen): void {
                $seen[] = $content;
            });
        $service = $this->service(null, $api, $this->createMock(Connection::class));
        $result = $service->attachTeams('resource', 5, [2, 3], false);
        $this->assertSame([2, 3], $result);
        $this->assertSame(
            [['team' => 2, 'resource' => 5], ['team' => 3, 'resource' => 5]],
            $seen
        );
    }

    public function testAttachTeamsResourceTemplateDomainUsesHyphenatedIdField(): void
    {
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->once())
            ->method('create')
            ->with('team-resource-template', ['team' => 2, 'resource-template' => 5]);
        $service = $this->service(null, $api, $this->createMock(Connection::class));
        $this->assertSame([2], $service->attachTeams('resource_template', 5, [2], false));
    }

    public function testAttachTeamsSiteDomainCreatesSiteRows(): void
    {
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->once())
            ->method('create')
            ->with('team-site', ['team' => 2, 'site' => 5]);
        $service = $this->service(null, $api, $this->createMock(Connection::class));
        $this->assertSame([2], $service->attachTeams('site', 5, [2], false));
    }

    public function testAttachTeamsCollapsesDuplicatesAndIgnoresNonPositiveIds(): void
    {
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->once())
            ->method('create')
            ->with('team-site', ['team' => 2, 'site' => 5]);
        $service = $this->service(null, $api, $this->createMock(Connection::class));
        $this->assertSame([2], $service->attachTeams('site', 5, [0, -1, 2, 2], false));
    }

    public function testAttachTeamsResourceWithMediaAttachesMediaRowsToo(): void
    {
        $seen = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn(['11', '12']);
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->exactly(3))
            ->method('create')
            ->with('team-resource', $this->callback(function (array $content): bool {
                return isset($content['team'], $content['resource']);
            }))
            ->willReturnCallback(function (string $resource, array $content) use (&$seen): void {
                $seen[] = $content;
            });
        $service = $this->service(null, $api, $connection);
        $this->assertSame([2], $service->attachTeams('resource', 5, [2]));
        $this->assertSame(
            [['team' => 2, 'resource' => 5], ['team' => 2, 'resource' => 11], ['team' => 2, 'resource' => 12]],
            $seen
        );
    }

    public function testAttachTeamsWithMediaFalseSkipsMediaQuery(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchFirstColumn');
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->once())->method('create');
        $service = $this->service(null, $api, $connection);
        $service->attachTeams('resource', 5, [2], false);
    }

    public function testAttachTeamsUnknownDomainThrows(): void
    {
        $service = $this->service(null, $this->createMock(ApiManager::class), $this->createMock(Connection::class));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"asset" not a valid team membership domain for TeamMembershipService.');
        $service->attachTeams('asset', 5, [2]);
    }

    public function testDetachTeamsChecksDeletePermissionPerTeamThenDeletes(): void
    {
        $seen = [];
        $connection = $this->createMock(Connection::class);
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->exactly(2))
            ->method('delete')
            ->willReturnCallback(function (string $resource, array $id, array $data) use (&$seen): void {
                $seen[] = [$resource, $id, $data];
            });
        $service = $this->service($this->user('global_admin'), $api, $connection);
        $result = $service->detachTeams('resource', 5, [2, 3], false);
        $this->assertSame([2, 3], $result);
        $this->assertSame(
            [
                ['team-resource', [], ['team' => 2, 'resource' => 5]],
                ['team-resource', [], ['team' => 3, 'resource' => 5]],
            ],
            $seen
        );
    }

    public function testDetachTeamsDeniedUserThrowsWithoutApiCall(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturn($this->flags([]));
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->never())->method('delete');
        $service = $this->service($this->user('user'), $api, $connection);
        $this->expectException(PermissionDeniedException::class);
        $service->detachTeams('resource', 5, [2], false);
    }

    public function testDetachTeamsResourceTemplateDomainChecksResourcePermission(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturn($this->flags(['can_delete_resources']));
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->once())
            ->method('delete')
            ->with('team-resource-template', [], ['team' => 2, 'resource-template' => 5]);
        $service = $this->service($this->user('user'), $api, $connection);
        $this->assertSame([2], $service->detachTeams('resource_template', 5, [2], false));
    }

    public function testDetachTeamsSiteDomainChecksSitePermission(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturn($this->flags(['can_delete_resources']));
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->never())->method('delete');
        $service = $this->service($this->user('user'), $api, $connection);
        $this->expectException(PermissionDeniedException::class);
        $service->detachTeams('site', 5, [2], false);
    }

    public function testDetachTeamsSiteDomainPassesIdentifiersAsSecondArgument(): void
    {
        $seen = [];
        $connection = $this->createMock(Connection::class);
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->once())
            ->method('delete')
            ->willReturnCallback(function (string $resource, array $id, array $data = []) use (&$seen): void {
                $seen[] = [$resource, $id, $data];
            });
        $service = $this->service($this->user('global_admin'), $api, $connection);
        $this->assertSame([2], $service->detachTeams('site', 5, [2], false));
        // TeamSiteAdapter::delete() reads the identifiers from the
        // request id (second argument), not the data (third).
        $this->assertSame([['team-site', ['team' => 2, 'site' => 5], []]], $seen);
    }

    public function testDetachTeamsResourceWithMediaRemovesMediaRowsToo(): void
    {
        $seen = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn(['11']);
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->exactly(2))
            ->method('delete')
            ->willReturnCallback(function (string $resource, array $id, array $data) use (&$seen): void {
                $seen[] = $data;
            });
        $service = $this->service($this->user('global_admin'), $api, $connection);
        $this->assertSame([2], $service->detachTeams('resource', 5, [2]));
        $this->assertSame(
            [['team' => 2, 'resource' => 5], ['team' => 2, 'resource' => 11]],
            $seen
        );
    }

    public function testDetachTeamsNoCurrentUserThrows(): void
    {
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->never())->method('delete');
        $service = $this->service(null, $api, $this->createMock(Connection::class));
        $this->expectException(PermissionDeniedException::class);
        $service->detachTeams('resource', 5, [2], false);
    }

    public function testSetTeamsComputesAddedAndRemovedAndCallsDetachThenAttach(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn(['2', '4']);
        $api = $this->createMock(ApiManager::class);
        $order = [];
        $api->method('delete')->willReturnCallback(function () use (&$order): void {
            $order[] = 'delete';
        });
        $api->method('create')->willReturnCallback(function () use (&$order): void {
            $order[] = 'create';
        });
        $service = $this->service($this->user('global_admin'), $api, $connection);
        $result = $service->setTeams('resource', 5, [4, 5], false);
        $this->assertSame(['added' => [5], 'removed' => [2]], $result);
        $this->assertSame(['delete', 'create'], $order);
    }

    public function testSetTeamsNullRemovesEveryTeam(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn(['2', '3']);
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->exactly(2))->method('delete');
        $api->expects($this->never())->method('create');
        $service = $this->service($this->user('global_admin'), $api, $connection);
        $result = $service->setTeams('resource', 5, null, false);
        $this->assertSame(['added' => [], 'removed' => [2, 3]], $result);
    }

    public function testSetTeamsSiteDomainDelegatesToSiteDeleteShape(): void
    {
        $seen = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn(['2', '4']);
        $api = $this->createMock(ApiManager::class);
        $api->method('delete')->willReturnCallback(function (string $resource, array $id, array $data = []) use (&$seen): void {
            $seen[] = ['delete', $resource, $id, $data];
        });
        $api->method('create')->willReturnCallback(function (string $resource, array $data) use (&$seen): void {
            $seen[] = ['create', $resource, $data];
        });
        $service = $this->service($this->user('global_admin'), $api, $connection);
        $result = $service->setTeams('site', 5, [4, 5], false);
        $this->assertSame(['added' => [5], 'removed' => [2]], $result);
        $this->assertSame(
            [
                ['delete', 'team-site', ['team' => 2, 'site' => 5], []],
                ['create', 'team-site', ['team' => 5, 'site' => 5]],
            ],
            $seen
        );
    }

    public function testSetTeamsUnchangedListsMakeNoApiCalls(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn(['2']);
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->never())->method('create');
        $api->expects($this->never())->method('delete');
        $service = $this->service($this->user('global_admin'), $api, $connection);
        $result = $service->setTeams('resource', 5, ['2'], false);
        $this->assertSame(['added' => [], 'removed' => []], $result);
    }
}
