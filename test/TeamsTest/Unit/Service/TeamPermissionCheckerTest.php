<?php
namespace TeamsTest\Unit\Service;

use Doctrine\DBAL\Connection;
use Omeka\Entity\User;
use Omeka\Test\TestCase;
use Teams\Service\TeamPermissionChecker;

/**
 * Unit tests for the team permission checker: the approved rule table,
 * aliases, evaluation order, and the current-team fallback.
 */
class TeamPermissionCheckerTest extends TestCase
{
    /**
     * Builds a checker over a mocked connection.
     */
    private function checker(Connection $connection): TeamPermissionChecker
    {
        return new TeamPermissionChecker($connection);
    }

    /**
     * Builds a user mock with a fixed id and role.
     *
     * @param int $id
     * @param string $role
     * @return User&\PHPUnit\Framework\MockObject\MockObject
     */
    private function user(int $id = 7, string $role = 'user'): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getRole')->willReturn($role);
        return $user;
    }

    /**
     * Builds a role flag row with the given columns set to 1.
     *
     * @param string[] $set Flags to set to 1; the rest are 0.
     * @return array<string, int|false>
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

    /**
     * Builds a connection whose current-team lookup returns $currentTeamId.
     *
     * @param int|string|false $currentTeamId
     * @return Connection&\PHPUnit\Framework\MockObject\MockObject
     */
    private function connectionWithCurrentTeam($currentTeamId, ?array $flagsForTeam = null, int $membershipTeamId = 3): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')
            ->willReturnCallback(function (string $sql) use ($currentTeamId): int|string|false {
                $this->assertStringContainsString('FROM team_user', $sql);
                return $currentTeamId;
            });
        $connection->method('fetchAssociative')
            ->willReturnCallback(function (string $sql, array $params = []) use ($flagsForTeam, $membershipTeamId) {
                $this->assertStringContainsString('LEFT JOIN team_role', $sql);
                if ((int) $params[1] !== $membershipTeamId) {
                    return false;
                }
                return $flagsForTeam;
            });
        return $connection;
    }

    /**
     * Provides every flag-rule cell of the approved table.
     *
     * @return array[]
     */
    public static function flagRuleCells(): array
    {
        return [
            'resource add' => ['resource', 'add', 'can_add_items'],
            'resource update' => ['resource', 'update', 'can_modify_resources'],
            'resource delete' => ['resource', 'delete', 'can_delete_resources'],
            'site add' => ['site', 'add', 'can_administer_sites'],
            'site update' => ['site', 'update', 'can_administer_sites'],
            'site delete' => ['site', 'delete', 'can_administer_sites'],
            'team update' => ['team', 'update', 'can_administer_team'],
            'team_user add' => ['team_user', 'add', 'can_administer_team'],
            'team_user update' => ['team_user', 'update', 'can_administer_team'],
            'team_user delete' => ['team_user', 'delete', 'can_administer_team'],
        ];
    }

    public function testGlobalAdminIsAllowedForEveryActionAndDomainWithoutLookup(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchOne');
        $connection->expects($this->never())->method('fetchAssociative');
        $checker = $this->checker($connection);

        foreach (TeamPermissionChecker::DOMAINS as $domain) {
            foreach (TeamPermissionChecker::ACTIONS as $action) {
                $this->assertTrue(
                    $checker->isAllowed($this->user(7, 'global_admin'), $action, $domain),
                    "global_admin must be allowed for $action/$domain"
                );
            }
        }
    }

    /**
     * @dataProvider flagRuleCells
     */
    public function testFlagRuleAllowsMemberWithThatFlag(string $domain, string $action, string $flag): void
    {
        $checker = $this->checker($this->connectionWithCurrentTeam(3, $this->flags([$flag])));

        $this->assertTrue($checker->isAllowed($this->user(), $action, $domain));
    }

    /**
     * @dataProvider flagRuleCells
     */
    public function testFlagRuleDeniesMemberWithoutThatFlag(string $domain, string $action, string $flag): void
    {
        // Same flag explicitly false.
        $falseFlags = $this->flags([$flag]);
        $falseFlags[$flag] = false;
        $checker = $this->checker($this->connectionWithCurrentTeam(3, $falseFlags));
        $this->assertFalse($checker->isAllowed($this->user(), $action, $domain), "$flag=false must deny $action/$domain");

        // Same flag null (role row without the permission).
        $nullFlags = $this->flags([$flag]);
        $nullFlags[$flag] = null;
        $checker = $this->checker($this->connectionWithCurrentTeam(3, $nullFlags));
        $this->assertFalse($checker->isAllowed($this->user(), $action, $domain), "$flag=null must deny $action/$domain");

        // A different flag set instead.
        $otherFlags = $this->flags(array_values(array_filter(
            ['can_administer_team', 'can_administer_sites', 'can_add_items', 'can_modify_resources', 'can_delete_resources'],
            static fn (string $f): bool => $f !== $flag
        )));
        $checker = $this->checker($this->connectionWithCurrentTeam(3, $otherFlags));
        $this->assertFalse($checker->isAllowed($this->user(), $action, $domain), "other flags must deny $action/$domain");
    }

    public function testGlobalAdminRulesDenyMembersEvenWithEveryFlag(): void
    {
        $cells = [
            ['team', 'add'],
            ['team', 'delete'],
            ['role', 'add'],
            ['role', 'update'],
            ['role', 'delete'],
        ];
        foreach ($cells as [$domain, $action]) {
            $checker = $this->checker($this->connectionWithCurrentTeam(3, $this->flags([
                'can_administer_team',
                'can_administer_sites',
                'can_add_items',
                'can_modify_resources',
                'can_delete_resources',
            ])));
            $this->assertFalse(
                $checker->isAllowed($this->user(), $action, $domain),
                "global_admin rule must deny $action/$domain for a flagged member"
            );
        }
    }

    public function testCreateActionBehavesLikeAdd(): void
    {
        $resourceChecker = $this->checker($this->connectionWithCurrentTeam(3, $this->flags(['can_add_items'])));
        $this->assertTrue($resourceChecker->isAllowed($this->user(), 'create', 'resource'));

        $siteChecker = $this->checker($this->connectionWithCurrentTeam(3, $this->flags(['can_administer_sites'])));
        $this->assertTrue($siteChecker->isAllowed($this->user(), 'create', 'site'));
    }

    public function testResourceDomainAliasesBehaveLikeResource(): void
    {
        $aliases = [
            'team_resource',
            'team_resource_template',
            'team_asset',
            'team-resource',
            'team-resource-template',
            'team-asset',
        ];
        foreach ($aliases as $domain) {
            $checker = $this->checker($this->connectionWithCurrentTeam(3, $this->flags(['can_add_items'])));
            $this->assertTrue(
                $checker->isAllowed($this->user(), 'add', $domain),
                "alias $domain must behave like resource"
            );
        }
    }

    public function testSiteDomainAliasesBehaveLikeSite(): void
    {
        foreach (['team_site', 'team-site'] as $domain) {
            $checker = $this->checker($this->connectionWithCurrentTeam(3, $this->flags(['can_administer_sites'])));
            $this->assertTrue(
                $checker->isAllowed($this->user(), 'add', $domain),
                "alias $domain must behave like site"
            );
        }
    }

    public function testUnknownActionThrowsInvalidArgumentException(): void
    {
        $checker = $this->checker($this->createMock(Connection::class));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"publish" not a valid action for TeamPermissionChecker.');
        $checker->isAllowed($this->user(), 'publish', 'resource');
    }

    public function testUnknownDomainThrowsInvalidArgumentException(): void
    {
        $checker = $this->checker($this->createMock(Connection::class));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"collection" not a valid domain for TeamPermissionChecker.');
        $checker->isAllowed($this->user(), 'add', 'collection');
    }

    public function testExplicitTeamIdIsUsedForTheMembershipLookup(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchOne');
        $connection->method('fetchAssociative')
            ->willReturnCallback(function (string $sql, array $params = []) {
                // Member of team 5 with the flag; team 6 is not a member.
                return (int) $params[1] === 5 ? $this->flags(['can_add_items']) : false;
            });
        $checker = $this->checker($connection);

        $this->assertTrue($checker->isAllowed($this->user(), 'add', 'resource', 5));
        $this->assertFalse($checker->isAllowed($this->user(), 'add', 'resource', 6));
    }

    public function testNullTeamIdResolvesTheCurrentTeam(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn('9');
        $connection->method('fetchAssociative')
            ->willReturnCallback(function (string $sql, array $params = []) {
                $this->assertSame([7, 9], array_map('intval', $params));
                return $this->flags(['can_add_items']);
            });
        $checker = $this->checker($connection);

        $this->assertTrue($checker->isAllowed($this->user(), 'add', 'resource', null));
    }

    public function testZeroTeamIdResolvesTheCurrentTeam(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn('9');
        $connection->method('fetchAssociative')
            ->willReturnCallback(function (string $sql, array $params = []) {
                $this->assertSame([7, 9], array_map('intval', $params));
                return $this->flags(['can_add_items']);
            });
        $checker = $this->checker($connection);

        $this->assertTrue($checker->isAllowed($this->user(), 'add', 'resource', 0));
    }

    public function testUserWithoutAnyMembershipIsDenied(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(false);
        $connection->expects($this->never())->method('fetchAssociative');
        $checker = $this->checker($connection);

        $this->assertFalse($checker->isAllowed($this->user(), 'add', 'resource'));
    }

    public function testMembershipWithoutARoleIsDenied(): void
    {
        // role_id null: the LEFT JOIN row exists but every flag is null.
        $nullFlags = array_fill_keys([
            'can_administer_team',
            'can_administer_sites',
            'can_add_items',
            'can_modify_resources',
            'can_delete_resources',
        ], null);
        $checker = $this->checker($this->connectionWithCurrentTeam(3, $nullFlags));

        $this->assertFalse($checker->isAllowed($this->user(), 'add', 'resource', 3));
    }

    public function testNoMembershipRowForTheTeamIsDenied(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturn(false);
        $checker = $this->checker($connection);

        $this->assertFalse($checker->isAllowed($this->user(), 'add', 'resource', 3));
    }
}
