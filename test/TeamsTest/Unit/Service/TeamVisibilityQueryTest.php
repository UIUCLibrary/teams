<?php
namespace TeamsTest\Unit\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;
use Laminas\Authentication\AuthenticationService;
use Laminas\Router\Http\RouteMatch;
use Omeka\Api\Manager as ApiManager;
use Omeka\Entity\Asset;
use Omeka\Entity\Item;
use Omeka\Entity\ItemSet;
use Omeka\Entity\Media;
use Omeka\Entity\ResourceTemplate;
use Omeka\Entity\Site;
use Omeka\Entity\User;
use Omeka\Entity\Vocabulary;
use Omeka\Mvc\Status;
use Omeka\Settings\Settings;
use Omeka\Test\TestCase;
use Teams\Entity\TeamAsset;
use Teams\Entity\TeamResource;
use Teams\Entity\TeamResourceTemplate;
use Teams\Entity\TeamSite;
use Teams\Entity\TeamUser;
use Teams\Service\TeamContext;
use Teams\Service\TeamVisibilityQuery;

/**
 * Unit tests for the API search team filter: bypass roles, join mapping,
 * the legacy orWhere() widening and the orphan filter.
 */
class TeamVisibilityQueryTest extends TestCase
{
    /**
     * Builds the service with the given collaborators.
     *
     * @param User|null $user The authenticated user.
     * @param Status|null $status The MVC status.
     * @param Connection|null $connection The database connection.
     * @param Settings|null $settings The settings service.
     * @param ApiManager|null $api The API manager.
     * @return TeamVisibilityQuery
     */
    private function service(
        ?User $user,
        ?Status $status = null,
        ?Connection $connection = null,
        ?Settings $settings = null,
        ?ApiManager $api = null
    ): TeamVisibilityQuery {
        $status ??= $this->status();
        $connection ??= $this->createMock(Connection::class);
        $auth = $this->createMock(AuthenticationService::class);
        $auth->method('getIdentity')->willReturn($user);
        $context = new TeamContext(
            $auth,
            $api ?? $this->createMock(ApiManager::class),
            $status,
            $connection
        );
        return new TeamVisibilityQuery(
            $context,
            $settings ?? $this->settings(),
            $status,
            $connection
        );
    }

    /**
     * Builds a settings mock answering the bypass-roles read.
     *
     * @param mixed $roles The configured bypass roles value.
     * @return Settings&\PHPUnit\Framework\MockObject\MockObject
     */
    private function settings($roles = ['editor']): Settings
    {
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->with('teams_filter_bypass_roles')->willReturn($roles);
        return $settings;
    }

    /**
     * Builds a user stub with a role and id.
     *
     * @param string $role The user role.
     * @param int $id The user id.
     * @return User&\PHPUnit\Framework\MockObject\MockObject
     */
    private function user(string $role = 'editor', int $id = 1): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getRole')->willReturn($role);
        return $user;
    }

    /**
     * Builds a status mock for site and non-site requests.
     *
     * @param bool $isSiteRequest Whether this is a site request.
     * @param string|null $siteSlug The route match site slug.
     * @return Status&\PHPUnit\Framework\MockObject\MockObject
     */
    private function status(bool $isSiteRequest = false, ?string $siteSlug = null): Status
    {
        $status = $this->createMock(Status::class);
        $status->method('isSiteRequest')->willReturn($isSiteRequest);
        if ($siteSlug !== null) {
            $routeMatch = $this->createMock(RouteMatch::class);
            $routeMatch->method('getParam')->with('site-slug')->willReturn($siteSlug);
            $status->method('getRouteMatch')->willReturn($routeMatch);
        }
        return $status;
    }

    /**
     * Builds a query builder with a root entity and alias.
     *
     * @return QueryBuilder
     */
    private function queryBuilder(): QueryBuilder
    {
        $em = $this->createMock(EntityManager::class);
        $em->method('getExpressionBuilder')->willReturn(new Expr());
        $qb = new QueryBuilder($em);
        $qb->from(Item::class, 'omeka_root');
        return $qb;
    }

    /**
     * Asserts that the query builder has no join, where or parameters.
     *
     * @param QueryBuilder $qb The query builder.
     */
    private function assertQueryUntouched(QueryBuilder $qb): void
    {
        $parts = $qb->getDQLParts();
        $this->assertSame([], $parts['join']);
        $this->assertNull($parts['where']);
        $this->assertCount(0, $qb->getParameters());
    }

    /**
     * Asserts the single join added to the query builder.
     *
     * @param QueryBuilder $qb The query builder.
     * @param string $joinType The expected join type.
     * @param string $joinEntity The expected joined entity.
     * @param string $alias The expected join alias.
     * @param string $condition The expected join condition.
     */
    private function assertJoin(
        QueryBuilder $qb,
        string $joinType,
        string $joinEntity,
        string $alias,
        string $condition
    ): void {
        $joins = $qb->getDQLParts()['join']['omeka_root'] ?? [];
        $this->assertCount(1, $joins);
        $join = $joins[0];
        $this->assertInstanceOf(Expr\Join::class, $join);
        $this->assertSame($joinType, $join->getJoinType());
        $this->assertSame($joinEntity, $join->getJoin());
        $this->assertSame($alias, $join->getAlias());
        $this->assertSame(Expr\Join::WITH, $join->getConditionType());
        $this->assertSame($condition, $join->getCondition());
    }

    /**
     * Asserts the string form of the query's where part.
     *
     * @param QueryBuilder $qb The query builder.
     * @param string $expected The expected where expression.
     */
    private function assertWhere(QueryBuilder $qb, string $expected): void
    {
        $where = $qb->getDQLParts()['where'];
        $this->assertNotNull($where);
        $this->assertSame($expected, (string) $where);
    }

    /**
     * Returns the query's bound parameters keyed by name.
     *
     * @param QueryBuilder $qb The query builder.
     * @return array<string, mixed>
     */
    private function parameterValues(QueryBuilder $qb): array
    {
        $values = [];
        foreach ($qb->getParameters() as $parameter) {
            $values[$parameter->getName()] = $parameter->getValue();
        }
        return $values;
    }

    public function testCanBypassIsFalseForLoggedOutUserWithoutConsultingSettings(): void
    {
        $settings = $this->createMock(Settings::class);
        $settings->expects($this->never())->method('get');
        $service = $this->service(null, settings: $settings);

        $this->assertFalse($service->canBypass(null, ['bypass_team_filter' => true]));
    }

    public function testCanBypassIsTrueForGlobalAdminWithTruthyFlagAndArraySetting(): void
    {
        $user = $this->user('global_admin');
        $service = $this->service($user, settings: $this->settings(['global_admin']));

        $this->assertTrue($service->canBypass($user, ['bypass_team_filter' => true]));
    }

    public function testCanBypassIsFalseWithoutBypassFlag(): void
    {
        $user = $this->user('global_admin');
        $service = $this->service($user, settings: $this->settings(['editor']));

        $this->assertFalse($service->canBypass($user, []));
    }

    /**
     * @dataProvider falsyBypassFlagProvider
     * @param mixed $flag The bypass flag value.
     */
    public function testCanBypassIsFalseForFalsyFlagValues($flag): void
    {
        $user = $this->user('global_admin');
        $service = $this->service($user, settings: $this->settings(['editor']));

        $this->assertFalse($service->canBypass($user, ['bypass_team_filter' => $flag]));
    }

    /**
     * Provides falsy bypass_team_filter values.
     *
     * @return array<string, array{0: mixed}>
     */
    public static function falsyBypassFlagProvider(): array
    {
        return [
            'false' => [false],
            'zero' => [0],
            'empty string' => [''],
            'null' => [null],
        ];
    }

    public function testCanBypassIsFalseForAnEditor(): void
    {
        $user = $this->user('editor');
        $service = $this->service($user, settings: $this->settings(['global_admin']));

        $this->assertFalse($service->canBypass($user, ['bypass_team_filter' => true]));
    }

    public function testCanBypassIsTrueForEditorListedInArraySetting(): void
    {
        $user = $this->user('editor');
        $service = $this->service($user, settings: $this->settings(['global_admin', 'editor']));

        $this->assertTrue($service->canBypass($user, ['bypass_team_filter' => true]));
    }

    public function testCanBypassIsTrueForSingleStringSettingMatchingRole(): void
    {
        $user = $this->user('editor');
        $service = $this->service($user, settings: $this->settings('editor'));

        $this->assertTrue($service->canBypass($user, ['bypass_team_filter' => true]));
    }

    public function testCanBypassIsFalseForSingleStringSettingWithoutBypassFlag(): void
    {
        $user = $this->user('editor');
        $service = $this->service($user, settings: $this->settings('editor'));

        $this->assertFalse($service->canBypass($user, []));
    }

    public function testCanBypassIsFalseForSingleStringSettingNotMatchingRole(): void
    {
        $user = $this->user('global_admin');
        $service = $this->service($user, settings: $this->settings('editor'));

        $this->assertFalse($service->canBypass($user, ['bypass_team_filter' => true]));
    }

    public function testCanBypassIsFalseForNullSetting(): void
    {
        $user = $this->user('global_admin');
        $service = $this->service($user, settings: $this->settings(null));

        $this->assertFalse($service->canBypass($user, ['bypass_team_filter' => true]));
    }

    public function testApplyLeavesQueryBuilderUntouchedWhenLoggedOut(): void
    {
        $qb = $this->queryBuilder();
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchOne');
        $connection->expects($this->never())->method('fetchFirstColumn');
        $settings = $this->createMock(Settings::class);
        $settings->expects($this->never())->method('get');
        $service = $this->service(null, connection: $connection, settings: $settings);

        $service->apply($qb, Item::class, ['team_id' => [3]]);

        $this->assertQueryUntouched($qb);
    }

    public function testApplyLeavesQueryBuilderUntouchedForNonSiteEntityOnSiteRequest(): void
    {
        $qb = $this->queryBuilder();
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchOne');
        $connection->expects($this->never())->method('fetchFirstColumn');
        $service = $this->service(
            $this->user('editor'),
            status: $this->status(true),
            connection: $connection
        );

        $service->apply($qb, Item::class, ['site_id' => 11]);

        $this->assertQueryUntouched($qb);
    }

    public function testListOfSitesFilterJoinsTeamSiteWithTheSitesTeams(): void
    {
        $qb = $this->queryBuilder();
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchOne')
            ->with('SELECT id FROM site WHERE slug = ?', ['main-site'])
            ->willReturn('11');
        $connection->expects($this->once())->method('fetchFirstColumn')
            ->with(
                'SELECT DISTINCT team_id FROM team_site WHERE site_id IN (?)',
                [[11]],
                [Connection::PARAM_INT_ARRAY]
            )
            ->willReturn(['4', '5']);
        $service = $this->service(
            $this->user('editor'),
            status: $this->status(true, 'main-site'),
            connection: $connection
        );

        $service->apply($qb, Site::class, []);

        $this->assertJoin($qb, Expr\Join::INNER_JOIN, TeamSite::class, 'ts', 'omeka_root.id = ts.site');
        $this->assertWhere($qb, 'ts.team IN (:team_ids)');
        $this->assertSame(['team_ids' => [4, 5]], $this->parameterValues($qb));
    }

    public function testListOfSitesFilterUsesEmptyTeamIdsForUnknownSlug(): void
    {
        $qb = $this->queryBuilder();
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchOne')
            ->with('SELECT id FROM site WHERE slug = ?', ['missing'])
            ->willReturn(false);
        $connection->expects($this->once())->method('fetchFirstColumn')
            ->with(
                'SELECT DISTINCT team_id FROM team_site WHERE site_id IN (?)',
                [[0]],
                [Connection::PARAM_INT_ARRAY]
            )
            ->willReturn([]);
        $service = $this->service(
            $this->user('editor'),
            status: $this->status(true, 'missing'),
            connection: $connection
        );

        $service->apply($qb, Site::class, []);

        $this->assertJoin($qb, Expr\Join::INNER_JOIN, TeamSite::class, 'ts', 'omeka_root.id = ts.site');
        $this->assertWhere($qb, 'ts.team IN (:team_ids)');
        $this->assertSame(['team_ids' => []], $this->parameterValues($qb));
    }

    /**
     * @dataProvider entityJoinProvider
     */
    public function testApplyJoinsTheMappedTeamTable(
        string $entityClass,
        string $joinEntity,
        string $teamAlias,
        string $joinColumn
    ): void {
        $qb = $this->queryBuilder();
        $service = $this->service($this->user('editor'));

        $service->apply($qb, $entityClass, ['team_id' => [3]]);

        $this->assertJoin(
            $qb,
            Expr\Join::LEFT_JOIN,
            $joinEntity,
            $teamAlias,
            "omeka_root.id = {$teamAlias}.{$joinColumn}"
        );
        $this->assertWhere($qb, "{$teamAlias}.team = :team_id");
        $this->assertSame(['team_id' => 3], $this->parameterValues($qb));
    }

    /**
     * Provides entity classes and their expected team join.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function entityJoinProvider(): array
    {
        return [
            'site' => [Site::class, TeamSite::class, 'ts', 'site'],
            'resource template' => [ResourceTemplate::class, TeamResourceTemplate::class, 'trt', 'resource_template'],
            'user' => [User::class, TeamUser::class, 'tu', 'user'],
            'asset' => [Asset::class, TeamAsset::class, 'ta', 'asset'],
            'item' => [Item::class, TeamResource::class, 'tr', 'resource'],
            'item set' => [ItemSet::class, TeamResource::class, 'tr', 'resource'],
            'media' => [Media::class, TeamResource::class, 'tr', 'resource'],
        ];
    }

    public function testApplyLeavesVocabularyUnfiltered(): void
    {
        $qb = $this->queryBuilder();
        $service = $this->service($this->user('editor'));

        $service->apply($qb, Vocabulary::class, ['team_id' => [3]]);

        $this->assertQueryUntouched($qb);
    }

    public function testApplyAddsSingleTeamPredicateWithoutOrWhere(): void
    {
        $qb = $this->queryBuilder();
        $service = $this->service($this->user('editor'));

        $service->apply($qb, Item::class, ['team_id' => [3]]);

        $this->assertInstanceOf(Expr\Andx::class, $qb->getDQLParts()['where']);
        $this->assertWhere($qb, 'tr.team = :team_id');
        $this->assertSame(['team_id' => 3], $this->parameterValues($qb));
    }

    public function testKnownBugTwoTeamsStillWidenWithOrWhereChain(): void
    {
        $qb = $this->queryBuilder();
        $service = $this->service($this->user('editor'));

        $service->apply($qb, Item::class, ['team_id' => [3, 4]]);

        $this->assertInstanceOf(Expr\Orx::class, $qb->getDQLParts()['where']);
        $this->assertWhere($qb, 'tr.team = :team_id OR (tr.team = :name0 OR tr.team = :name1)');
        $this->assertSame(
            ['team_id' => 3, 'name0' => 3, 'name1' => 4],
            $this->parameterValues($qb)
        );
    }

    public function testApplyLeavesQueryBuilderUntouchedForZeroSentinel(): void
    {
        $qb = $this->queryBuilder();
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(false);
        $service = $this->service($this->user('editor', 7), connection: $connection);

        $service->apply($qb, Item::class, []);

        $this->assertQueryUntouched($qb);
    }

    public function testApplyUsesSiteTeamsForSiteIdQuery(): void
    {
        $qb = $this->queryBuilder();
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchFirstColumn')
            ->with(
                'SELECT DISTINCT team_id FROM team_site WHERE site_id IN (?)',
                [[11]],
                [Connection::PARAM_INT_ARRAY]
            )
            ->willReturn(['4']);
        $service = $this->service($this->user('editor'), connection: $connection);

        $service->apply($qb, Item::class, ['site_id' => 11]);

        $this->assertJoin(
            $qb,
            Expr\Join::LEFT_JOIN,
            TeamResource::class,
            'tr_si',
            'omeka_root.id = tr_si.resource'
        );
        $this->assertWhere($qb, 'tr_si.team = :team_id');
        $this->assertSame(['team_id' => 4], $this->parameterValues($qb));
    }

    public function testApplySkipsSiteIdFilterForItemSet(): void
    {
        $qb = $this->queryBuilder();
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchFirstColumn');
        $service = $this->service($this->user('editor'), connection: $connection);

        $service->apply($qb, ItemSet::class, ['site_id' => 11]);

        $this->assertQueryUntouched($qb);
    }

    public function testApplyUsesDenySentinelForTeamlessSite(): void
    {
        $qb = $this->queryBuilder();
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([]);
        $service = $this->service($this->user('editor'), connection: $connection);

        $service->apply($qb, Item::class, ['site_id' => 11]);

        $this->assertJoin(
            $qb,
            Expr\Join::LEFT_JOIN,
            TeamResource::class,
            'tr_si',
            'omeka_root.id = tr_si.resource'
        );
        $this->assertWhere($qb, 'tr_si.team = :team_id');
        $this->assertSame(['team_id' => 0], $this->parameterValues($qb));
    }

    public function testApplyLeavesQueryBuilderUntouchedForGlobalAdminBypass(): void
    {
        $qb = $this->queryBuilder();
        $service = $this->service(
            $this->user('global_admin'),
            settings: $this->settings(['global_admin'])
        );

        $service->apply($qb, Item::class, ['bypass_team_filter' => true, 'team_id' => [3]]);

        $this->assertQueryUntouched($qb);
    }

    public function testApplyOrphansLeavesQueryBuilderUntouchedWhenKeyAbsent(): void
    {
        $qb = $this->queryBuilder();
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchFirstColumn');
        $service = $this->service($this->user('editor'), connection: $connection);

        $service->applyOrphans($qb, ['foo' => 1]);

        $this->assertQueryUntouched($qb);
    }

    public function testApplyOrphansExcludesTeamResourceIds(): void
    {
        $qb = $this->queryBuilder();
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchFirstColumn')
            ->with('SELECT DISTINCT resource_id FROM team_resource')
            ->willReturn([1, 2]);
        $service = $this->service($this->user('editor'), connection: $connection);

        $service->applyOrphans($qb, ['orphans' => 1]);

        $this->assertWhere($qb, 'omeka_root.id NOT IN(1, 2)');
    }

    public function testApplyOrphansStillAppliesForOrphansZero(): void
    {
        $qb = $this->queryBuilder();
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchFirstColumn')->willReturn([5]);
        $service = $this->service($this->user('editor'), connection: $connection);

        $service->applyOrphans($qb, ['orphans' => 0]);

        $this->assertWhere($qb, 'omeka_root.id NOT IN(5)');
    }
}
