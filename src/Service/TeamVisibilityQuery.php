<?php
namespace Teams\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;
use Omeka\Entity\Asset;
use Omeka\Entity\ItemSet;
use Omeka\Entity\ResourceTemplate;
use Omeka\Entity\Site;
use Omeka\Entity\User;
use Omeka\Entity\Vocabulary;
use Omeka\Mvc\Status;
use Omeka\Settings\Settings;
use Teams\Entity\TeamAsset;
use Teams\Entity\TeamResource;
use Teams\Entity\TeamResourceTemplate;
use Teams\Entity\TeamSite;
use Teams\Entity\TeamUser;

/**
 * Adds the team restriction to API search queries.
 *
 * Owns the single join map from resource entity classes to their team tables
 * and reproduces the legacy visibility predicates (ADR-018), including the
 * orWhere() widening and bypass-role quirks deliberately kept until their
 * labelled bug work packages.
 *
 * Registered non-shared because it holds the request-scoped TeamContext,
 * whose memoised reads must not outlive a single API dispatch.
 */
final class TeamVisibilityQuery
{
    private const JOIN_MAP = [
        Site::class => [TeamSite::class, 'ts', 'site'],
        ResourceTemplate::class => [TeamResourceTemplate::class, 'trt', 'resource_template'],
        User::class => [TeamUser::class, 'tu', 'user'],
        Asset::class => [TeamAsset::class, 'ta', 'asset'],
    ];

    private const DEFAULT_JOIN = [TeamResource::class, 'tr', 'resource'];

    public function __construct(
        private TeamContext $context,
        private Settings $settings,
        private Status $status,
        private Connection $connection,
    ) {
    }

    /**
     * Adds the team filter for a search query.
     *
     * Logged-out searches are never filtered. Site requests only filter the
     * list-of-sites search; every other search joins the team table matching
     * the resource type, or TeamResource for item sets, media and items.
     *
     * @param QueryBuilder $qb The search query builder.
     * @param string $entityClass The searched entity class.
     * @param array $query The search query.
     * @param string $alias The root entity alias.
     */
    public function apply(QueryBuilder $qb, string $entityClass, array $query, string $alias = 'omeka_root'): void
    {
        $user = $this->context->currentUser();
        if ($user === null) {
            return;
        }

        if ($this->status->isSiteRequest()) {
            if ($entityClass === Site::class) {
                $siteId = (int) $this->connection->fetchOne(
                    'SELECT id FROM site WHERE slug = ?',
                    [$this->status->getRouteMatch()->getParam('site-slug')]
                );
                $teamIds = $this->context->teamIdsForSite($siteId);

                $qb->join(TeamSite::class, 'ts', Expr\Join::WITH, "{$alias}.id = ts.site")
                    ->andWhere('ts.team IN (:team_ids)')
                    ->setParameter('team_ids', $teamIds);
            }
            return;
        }

        if ($this->canBypass($user, $query)) {
            return;
        }

        if (isset($query['site_id'])) {
            if ($entityClass === ItemSet::class) {
                return;
            }
            $teamIds = $this->context->teamIdsForSite((int) $query['site_id']) ?: [0];
            $qb->leftJoin(TeamResource::class, 'tr_si', Expr\Join::WITH, "{$alias}.id = tr_si.resource");
            $this->andTeamIn($qb, 'tr_si', $teamIds);
            return;
        }

        $teamIds = $this->context->teamIdsForSearch($query);
        if ($teamIds === [0]) {
            return;
        }
        if ($entityClass === Vocabulary::class) {
            return;
        }
        $join = self::JOIN_MAP[$entityClass] ?? self::DEFAULT_JOIN;
        [$joinEntity, $teamAlias, $joinColumn] = $join;
        $qb->leftJoin($joinEntity, $teamAlias, Expr\Join::WITH, "{$alias}.id = {$teamAlias}.{$joinColumn}");
        $this->andTeamIn($qb, $teamAlias, $teamIds);
    }

    /**
     * Adds the legacy team predicate to a query.
     *
     * Reproduces the legacy predicate including the orWhere() widening: the
     * first team is matched with andWhere(), and any further teams are added
     * as an OR chain. The widening is deliberately kept until the labelled
     * bug work package (ADR-018), pinned by
     * VisibilityContextTest::testKnownBugAllUserTeamsSearchWidensOtherSearchCriteria.
     *
     * @param QueryBuilder $qb The search query builder.
     * @param string $teamAlias The joined team table alias.
     * @param int[] $teamIds The team ids to filter by.
     */
    private function andTeamIn(QueryBuilder $qb, string $teamAlias, array $teamIds): void
    {
        $qb->andWhere($teamAlias . '.team = :team_id')
            ->setParameter('team_id', $teamIds[0]);
        if (count($teamIds) > 1) {
            $orX = $qb->expr()->orX();
            $i = 0;
            foreach ($teamIds as $value) {
                $orX->add($qb->expr()->eq($teamAlias . '.team', ':name' . $i));
                $qb->setParameter('name' . $i, $value);
                $i++;
            }
            $qb->orWhere($orX);
        }
    }

    /**
     * Checks whether the query asks to bypass the team filter for the user.
     *
     * Reproduces two legacy setting quirks kept until the labelled bug work
     * package: an array setting is replaced by ['global_admin'], so other
     * configured roles cannot bypass (pinned by
     * VisibilityBypassTest::testKnownBugEditorListedInSettingArrayStillSeesOnlyCurrentTeamItems),
     * and a bare string setting triggers "[] operator not supported for
     * strings" before the flag is checked (pinned by
     * VisibilityBypassTest::testKnownBugSingleStringSettingThrowsErrorOnSearch).
     *
     * @param User|null $user The authenticated user.
     * @param array $query The search query.
     * @return bool True when the team filter is bypassed.
     */
    public function canBypass(?User $user, array $query): bool
    {
        if ($user === null) {
            return false;
        }
        $roles = $this->settings->get('teams_filter_bypass_roles');
        if (!is_array($roles)) {
            $roles[] = $roles;
        } else {
            $roles = ['global_admin'];
        }
        return isset($query['bypass_team_filter'])
            && $query['bypass_team_filter']
            && in_array($user->getRole(), $roles);
    }

    /**
     * Restricts an orphan search to resources that belong to no team.
     *
     * Applies whenever the query contains the orphans key, including
     * orphans => 0.
     *
     * @param QueryBuilder $qb The search query builder.
     * @param array $query The search query.
     * @param string $alias The root entity alias.
     */
    public function applyOrphans(QueryBuilder $qb, array $query, string $alias = 'omeka_root'): void
    {
        if (!array_key_exists('orphans', $query)) {
            return;
        }
        $resourceIds = $this->connection->fetchFirstColumn('SELECT DISTINCT resource_id FROM team_resource');
        $qb->andWhere($qb->expr()->notIn($alias . '.id', $resourceIds));
    }
}
