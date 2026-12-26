<?php
namespace TeamsTest\Unit\Service;

use Doctrine\DBAL\Connection;
use Laminas\Authentication\AuthenticationService;
use Omeka\Api\Exception\BadRequestException;
use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Response;
use Omeka\Entity\User;
use Omeka\Mvc\Status;
use Omeka\Test\TestCase;
use Teams\Service\TeamContext;

/**
 * Unit tests for the request-scoped team context: who is asking, which
 * teams apply, and (ADR-018) that resolving it never writes.
 */
class TeamContextTest extends TestCase
{
    /**
     * Builds a context from the given collaborators.
     *
     * @param AuthenticationService $auth
     * @param ApiManager $api
     * @param Status $status
     * @param Connection $connection
     * @return TeamContext
     */
    private function context(AuthenticationService $auth, ApiManager $api, Status $status, Connection $connection): TeamContext
    {
        return new TeamContext($auth, $api, $status, $connection);
    }

    /**
     * Builds an auth service resolving to the given user, or logged out.
     *
     * @param User|null $user
     * @return AuthenticationService&\PHPUnit\Framework\MockObject\MockObject
     */
    private function authFor(?User $user): AuthenticationService
    {
        $auth = $this->createMock(AuthenticationService::class);
        $auth->method('getIdentity')->willReturn($user);
        return $auth;
    }

    /**
     * Builds a user stub with a fixed id.
     *
     * @param int $id
     * @return User&\PHPUnit\Framework\MockObject\MockObject
     */
    private function user(int $id): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        return $user;
    }

    /**
     * Builds a connection answering membership reads.
     *
     * @param int|string|false $currentTeamId Value of the is_current lookup.
     * @param int|string|false $firstTeamId Value of the first-membership lookup.
     * @return Connection&\PHPUnit\Framework\MockObject\MockObject
     */
    private function membershipConnection($currentTeamId = false, $firstTeamId = false): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')
            ->willReturnCallback(function (string $sql) use ($currentTeamId, $firstTeamId) {
                if (str_contains($sql, 'is_current')) {
                    return $currentTeamId;
                }
                if (str_contains($sql, 'ORDER BY id')) {
                    return $firstTeamId;
                }
                $this->fail("Unexpected fetchOne query: $sql");
            });
        return $connection;
    }

    /**
     * Builds a status answering whether this is a site request.
     *
     * @param bool $isSiteRequest
     * @return Status&\PHPUnit\Framework\MockObject\MockObject
     */
    private function status(bool $isSiteRequest = false): Status
    {
        $status = $this->createMock(Status::class);
        $status->method('isSiteRequest')->willReturn($isSiteRequest);
        return $status;
    }

    public function testCurrentUserIsNullWhenLoggedOut(): void
    {
        $context = $this->context(
            $this->authFor(null),
            $this->createMock(ApiManager::class),
            $this->status(),
            $this->createMock(Connection::class)
        );

        $this->assertNull($context->currentUser());
    }

    public function testCurrentUserIsNullForANonUserIdentity(): void
    {
        $auth = $this->createMock(AuthenticationService::class);
        $auth->method('getIdentity')->willReturn('someone-else');
        $context = $this->context(
            $auth,
            $this->createMock(ApiManager::class),
            $this->status(),
            $this->createMock(Connection::class)
        );

        $this->assertNull($context->currentUser());
    }

    public function testCurrentUserIsMemoisedPerRequest(): void
    {
        $user = $this->user(7);
        $auth = $this->createMock(AuthenticationService::class);
        $auth->expects($this->once())->method('getIdentity')->willReturn($user);
        $context = $this->context(
            $auth,
            $this->createMock(ApiManager::class),
            $this->status(),
            $this->createMock(Connection::class)
        );

        $context->currentUser();
        $this->assertSame($user, $context->currentUser());
    }

    public function testCurrentTeamIdPrefersTheCurrentMembership(): void
    {
        $context = $this->context(
            $this->authFor($this->user(1)),
            $this->createMock(ApiManager::class),
            $this->status(),
            $this->membershipConnection('42')
        );

        $this->assertSame(42, $context->currentTeamId());
    }

    public function testCurrentTeamIdFallsBackToTheFirstMembershipWithoutWriting(): void
    {
        $connection = $this->membershipConnection(false, '7');
        $connection->expects($this->never())->method('executeStatement');
        $connection->expects($this->never())->method('executeQuery');
        $context = $this->context(
            $this->authFor($this->user(1)),
            $this->createMock(ApiManager::class),
            $this->status(),
            $connection
        );

        $this->assertSame(7, $context->currentTeamId());
    }

    public function testCurrentTeamIdIsNullWithoutMemberships(): void
    {
        $context = $this->context(
            $this->authFor($this->user(1)),
            $this->createMock(ApiManager::class),
            $this->status(),
            $this->membershipConnection()
        );

        $this->assertNull($context->currentTeamId());
    }

    public function testCurrentTeamIdIsLoggedOutForAnonymousUsers(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchOne');
        $context = $this->context(
            $this->authFor(null),
            $this->createMock(ApiManager::class),
            $this->status(),
            $connection
        );

        $this->assertNull($context->currentTeamId());
    }

    public function testCurrentTeamIdIsMemoised(): void
    {
        $connection = $this->membershipConnection('42');
        $connection->expects($this->exactly(1))->method('fetchOne');
        $context = $this->context(
            $this->authFor($this->user(1)),
            $this->createMock(ApiManager::class),
            $this->status(),
            $connection
        );

        $this->assertSame(42, $context->currentTeamId());
        // Memoised: fetchOne runs once.
        $context->currentTeamId();
    }

    public function testUserTeamIdsReturnsEveryMembership(): void
    {
        // returnScalar yields a keyed array; the ids come back plain.
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->once())->method('search')
            ->with('team-user', ['user' => 3], ['returnScalar' => 'team'])
            ->willReturn(new Response(['a' => 5, 'b' => 6]));
        $context = $this->context(
            $this->authFor($this->user(3)),
            $api,
            $this->status(),
            $this->createMock(Connection::class)
        );

        $this->assertSame([5, 6], $context->userTeamIds());
        // Memoised: search() runs once.
        $context->userTeamIds();
    }

    public function testUserTeamIdsIsEmptyWhenLoggedOut(): void
    {
        $api = $this->createMock(ApiManager::class);
        $api->expects($this->never())->method('search');
        $context = $this->context(
            $this->authFor(null),
            $api,
            $this->status(),
            $this->createMock(Connection::class)
        );

        $this->assertSame([], $context->userTeamIds());
    }

    public function testTeamIdsForSiteReturnsTheSitesTeams(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')
            ->with(
                $this->stringContains('team_site'),
                $this->equalTo([[11]]),
                $this->equalTo([Connection::PARAM_INT_ARRAY])
            )
            ->willReturn(['4']);
        $context = $this->context(
            $this->authFor(null),
            $this->createMock(ApiManager::class),
            $this->status(),
            $connection
        );

        $this->assertSame([4], $context->teamIdsForSite(11));
    }

    public function testTeamIdsForSiteIsEmptyForATeamlessSite(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([]);
        $context = $this->context(
            $this->authFor(null),
            $this->createMock(ApiManager::class),
            $this->status(),
            $connection
        );

        $this->assertSame([], $context->teamIdsForSite(11));
    }

    public function testSearchWithExplicitTeamIdsKeepsIntegers(): void
    {
        $context = $this->context(
            $this->authFor($this->user(1)),
            $this->createMock(ApiManager::class),
            $this->status(),
            $this->createMock(Connection::class)
        );

        $this->assertSame([3, 9], $context->teamIdsForSearch(['team_id' => [3, 9]]));
    }

    public function testSearchRejectsNonIntegerTeamIds(): void
    {
        $context = $this->context(
            $this->authFor($this->user(1)),
            $this->createMock(ApiManager::class),
            $this->status(),
            $this->createMock(Connection::class)
        );

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('team id has to be an integer');

        $context->teamIdsForSearch(['team_id' => ['3']]);
    }

    public function testSearchOnSiteRequestUsesTheSitesTeams(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn(['4', '5']);
        $context = $this->context(
            $this->authFor(null),
            $this->createMock(ApiManager::class),
            $this->status(true),
            $connection
        );

        $this->assertSame([4, 5], $context->teamIdsForSearch(['site_id' => 11]));
    }

    public function testSearchOnSiteRequestWithoutTeamsFallsBackToTheSentinel(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([]);
        $context = $this->context(
            $this->authFor(null),
            $this->createMock(ApiManager::class),
            $this->status(true),
            $connection
        );

        $this->assertSame([0], $context->teamIdsForSearch(['site_id' => 11]));
    }

    public function testSearchOnSiteRequestWithoutSiteIdFallsBackToTheSentinel(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchFirstColumn');
        $context = $this->context(
            $this->authFor(null),
            $this->createMock(ApiManager::class),
            $this->status(true),
            $connection
        );

        $this->assertSame([0], $context->teamIdsForSearch([]));
    }

    public function testSearchWithAllUserTeamsUsesEveryMembership(): void
    {
        $api = $this->createMock(ApiManager::class);
        $api->method('search')->willReturn(new Response([5, 6]));
        $context = $this->context(
            $this->authFor($this->user(3)),
            $api,
            $this->status(),
            $this->createMock(Connection::class)
        );

        $this->assertSame([5, 6], $context->teamIdsForSearch(['all_user_teams' => 1]));
    }

    public function testSearchUsesTheCurrentTeamByDefault(): void
    {
        $context = $this->context(
            $this->authFor($this->user(1)),
            $this->createMock(ApiManager::class),
            $this->status(),
            $this->membershipConnection('8')
        );

        $this->assertSame([8], $context->teamIdsForSearch([]));
    }

    public function testSearchWithoutAnyTeamFallsBackToTheSentinel(): void
    {
        $context = $this->context(
            $this->authFor($this->user(1)),
            $this->createMock(ApiManager::class),
            $this->status(),
            $this->membershipConnection()
        );

        $this->assertSame([0], $context->teamIdsForSearch([]));
    }

    public function testSearchLoggedOutFallsBackToTheSentinel(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchOne');
        $context = $this->context(
            $this->authFor(null),
            $this->createMock(ApiManager::class),
            $this->status(),
            $connection
        );

        $this->assertSame([0], $context->teamIdsForSearch([]));
    }
}
