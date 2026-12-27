<?php
namespace Teams\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Laminas\Log\LoggerInterface;
use Omeka\Entity\EntityInterface;
use Omeka\Entity\Item;
use Omeka\Entity\Resource;
use Omeka\Entity\Site;
use Omeka\Entity\SitePermission;
use Omeka\Entity\User;
use Omeka\Settings\UserSettings;
use Teams\Entity\TeamResource;
use Teams\Entity\TeamRole;
use Teams\Entity\TeamSite;
use Teams\Entity\TeamUser;
use Teams\Service\CoreProjection\ProjectionDiff;

/**
 * The single writer of team-derived core state (ADR-004, ADR-016).
 *
 * Teams is the source of truth for three pieces of core Omeka state, which
 * this service keeps equal to what the teams grant:
 *
 * - Item sites (item_site), on team sites: an item is on a team site if and
 *   only if one of its teams includes that site. Sites in no team are left
 *   alone.
 * - Site permissions (site_permission) on team sites: a user has a
 *   permission on a team site if and only if one of their teams includes it;
 *   admin if any of those teams' roles can add site pages, else viewer
 *   (ADR-020).
 * - Default item sites (the default_item_sites user setting) of team
 *   members: the sites of their current team (ADR-019).
 *
 * Writers never call this service. It listens to entity events for team
 * links (wired in Module::attachListeners()), only records which items,
 * sites and users are affected, and recomputes them when the outermost API
 * write finishes (Teams\Api\Manager) or when flushPending() is called.
 * plan() computes the changes without writing them, which is the dry run
 * behind the consequence previews (ADR-017).
 */
class CoreProjectionSync
{
    private const DEFAULT_ITEM_SITES = 'default_item_sites';

    /**
     * Guards against changes made while applying re-triggering forever.
     */
    private const MAX_PASSES = 3;

    private Connection $connection;

    private EntityManager $entityManager;

    private UserSettings $userSettings;

    private LoggerInterface $logger;

    /**
     * @var array<string, array<int, true>> Affected ids by kind.
     */
    private array $pending = [];

    private bool $everything = false;

    /**
     * Whether apply() is writing, so the item updates it causes are not
     * recorded as new changes.
     */
    private bool $applying = false;

    public function __construct(
        Connection $connection,
        EntityManager $entityManager,
        UserSettings $userSettings,
        LoggerInterface $logger
    ) {
        $this->connection = $connection;
        $this->entityManager = $entityManager;
        $this->userSettings = $userSettings;
        $this->logger = $logger;
        $this->discardPending();
    }

    /**
     * Records the core state affected by a change to a team link.
     *
     * Called for persisted, updated and removed TeamResource, TeamSite and
     * TeamUser entities, for updated TeamRole entities, and for persisted
     * and updated items, whose sites a write may have edited directly. Only
     * records ids: it runs during a flush, when nothing may be written.
     *
     * @param object $entity
     */
    public function recordChange(object $entity): void
    {
        if ($entity instanceof Item) {
            if (!$this->applying) {
                $this->mark('items', $entity->getId());
            }
        } elseif ($entity instanceof TeamResource) {
            $this->mark('items', $this->idOf($entity->getResource()));
        } elseif ($entity instanceof TeamSite) {
            $this->mark('sites', $this->idOf($entity->getSite()));
            // Every item and member of the team may gain or lose the site.
            $this->mark('teamItemsAndUsers', $this->idOf($entity->getTeam()));
        } elseif ($entity instanceof TeamUser) {
            $this->mark('users', $this->idOf($entity->getUser()));
            // The member's permissions on every site of the team may change.
            $this->mark('teamSites', $this->idOf($entity->getTeam()));
        } elseif ($entity instanceof TeamRole) {
            $this->mark('roles', $entity->getId());
        }
    }

    /**
     * Records the members affected by a site that is about to be deleted.
     *
     * The database removes the site's team_site rows by cascade, which fires
     * no entity events, and core removes its item and permission rows; this
     * keeps members' default item sites from pointing at the deleted site.
     *
     * @param int $siteId
     */
    public function recordSiteRemoval(int $siteId): void
    {
        $userIds = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT tu.user_id FROM team_user tu JOIN team_site ts ON ts.team_id = tu.team_id WHERE ts.site_id = ?',
            [$siteId]
        );
        foreach ($userIds as $userId) {
            $this->mark('users', (int) $userId);
        }
    }

    /**
     * Marks all team-derived core state for recomputation (rebuild).
     */
    public function recordEverything(): void
    {
        $this->everything = true;
    }

    /**
     * Returns the recorded changes, to restore after a rolled-back write.
     *
     * @return array
     */
    public function snapshotPending(): array
    {
        return [$this->pending, $this->everything];
    }

    /**
     * Replaces the recorded changes with a snapshot.
     *
     * @param array $snapshot From snapshotPending().
     */
    public function restorePending(array $snapshot): void
    {
        [$this->pending, $this->everything] = $snapshot;
    }

    public function hasPending(): bool
    {
        return $this->everything || (bool) array_filter($this->pending);
    }

    public function discardPending(): void
    {
        $this->pending = array_fill_keys(['items', 'sites', 'users', 'teamItemsAndUsers', 'teamSites', 'roles'], []);
        $this->everything = false;
    }

    /**
     * Computes the changes needed to bring the affected core state in line
     * with the teams, without writing anything.
     *
     * @return ProjectionDiff
     */
    public function plan(): ProjectionDiff
    {
        $diff = new ProjectionDiff();
        if (!$this->hasPending()) {
            return $diff;
        }
        [$itemIds, $siteIds, $userIds] = $this->affectedIds();
        $this->planItemSites($diff, $itemIds, $siteIds);
        $this->planPermissions($diff, $siteIds);
        $this->planDefaultItemSites($diff, $userIds);
        return $diff;
    }

    /**
     * Writes a planned set of changes.
     *
     * Entities already managed by Doctrine in this request are updated
     * through the entity manager, so they stay consistent with the
     * database; everything else is written with set-based SQL.
     *
     * @param ProjectionDiff $diff
     */
    public function apply(ProjectionDiff $diff): void
    {
        if ($diff->isEmpty()) {
            return;
        }
        $this->applying = true;
        try {
            $this->applyItemSites($diff);
            $this->applyPermissions($diff);
            foreach ($diff->defaultItemSites as $userId => $siteIds) {
                $this->userSettings->set(self::DEFAULT_ITEM_SITES, $siteIds, $userId);
            }
            $this->entityManager->flush();
        } finally {
            $this->applying = false;
        }
        $this->logger->info('[Teams] Core projection updated: ' . json_encode($diff->summary()));
    }

    /**
     * Applies everything recorded so far, then forgets it.
     *
     * @return ProjectionDiff The changes made.
     */
    public function flushPending(): ProjectionDiff
    {
        $applied = new ProjectionDiff();
        for ($pass = 0; $pass < self::MAX_PASSES && $this->hasPending(); $pass++) {
            $diff = $this->plan();
            $this->discardPending();
            $this->apply($diff);
            $applied = $diff;
        }
        if ($this->hasPending()) {
            $this->logger->warn('[Teams] Core projection still had pending changes after ' . self::MAX_PASSES . ' passes.');
            $this->discardPending();
        }
        return $applied;
    }

    /**
     * Recomputes all team-derived core state.
     *
     * @return ProjectionDiff The changes made.
     */
    public function rebuild(): ProjectionDiff
    {
        $this->recordEverything();
        return $this->flushPending();
    }

    /**
     * @return array{0: int[], 1: int[], 2: int[]} Item, site and user ids.
     */
    private function affectedIds(): array
    {
        $items = array_keys($this->pending['items']);
        $sites = array_keys($this->pending['sites']);
        $users = array_keys($this->pending['users']);

        if ($this->everything) {
            $items = array_merge($items,
                $this->ids('SELECT resource_id FROM team_resource'),
                $this->ids('SELECT item_id FROM item_site WHERE site_id IN (SELECT site_id FROM team_site)'));
            $sites = array_merge($sites, $this->ids('SELECT site_id FROM team_site'));
            $users = array_merge($users, $this->ids('SELECT user_id FROM team_user'));
        }
        if ($teams = array_keys($this->pending['teamItemsAndUsers'])) {
            $items = array_merge($items, $this->ids('SELECT resource_id FROM team_resource WHERE team_id IN (?)', [$teams]));
            $users = array_merge($users, $this->ids('SELECT user_id FROM team_user WHERE team_id IN (?)', [$teams]));
        }
        if ($teams = array_keys($this->pending['teamSites'])) {
            $sites = array_merge($sites, $this->ids('SELECT site_id FROM team_site WHERE team_id IN (?)', [$teams]));
        }
        if ($roles = array_keys($this->pending['roles'])) {
            $sites = array_merge($sites, $this->ids(
                'SELECT DISTINCT ts.site_id FROM team_user tu JOIN team_site ts ON ts.team_id = tu.team_id WHERE tu.role_id IN (?)',
                [$roles]
            ));
        }

        // Item candidates may include media and other resources; the item
        // site queries select items only, so they need no filtering here.
        return [
            $this->sortedIds($items),
            $this->existing('site', $sites),
            $this->existing('user', $users),
        ];
    }

    /**
     * @param ProjectionDiff $diff
     * @param int[] $itemIds
     * @param int[] $changedSiteIds Sites whose teams changed, managed even if
     *     they are no longer in any team.
     */
    private function planItemSites(ProjectionDiff $diff, array $itemIds, array $changedSiteIds): void
    {
        if (!$itemIds) {
            return;
        }
        $target = $this->pairs(
            'SELECT DISTINCT tr.resource_id, ts.site_id FROM team_resource tr JOIN item i ON i.id = tr.resource_id JOIN team_site ts ON ts.team_id = tr.team_id WHERE tr.resource_id IN (?)',
            [$itemIds]
        );
        $current = $this->pairs(
            'SELECT item_id, site_id FROM item_site WHERE item_id IN (?) AND (site_id IN (SELECT site_id FROM team_site) OR site_id IN (?))',
            [$itemIds, $changedSiteIds ?: [0]]
        );
        foreach (array_keys($target + $current) as $itemId) {
            $want = $target[$itemId] ?? [];
            $have = $current[$itemId] ?? [];
            if ($add = array_values(array_diff($want, $have))) {
                $diff->itemSitesToAdd[$itemId] = $add;
            }
            if ($remove = array_values(array_diff($have, $want))) {
                $diff->itemSitesToRemove[$itemId] = $remove;
            }
        }
    }

    /**
     * @param ProjectionDiff $diff
     * @param int[] $siteIds
     */
    private function planPermissions(ProjectionDiff $diff, array $siteIds): void
    {
        if (!$siteIds) {
            return;
        }
        $target = [];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT ts.site_id, tu.user_id, MAX(COALESCE(r.can_administer_sites, 0)) AS can_manage
             FROM team_site ts
             JOIN team_user tu ON tu.team_id = ts.team_id
             LEFT JOIN team_role r ON r.id = tu.role_id
             WHERE ts.site_id IN (?)
             GROUP BY ts.site_id, tu.user_id',
            [$siteIds],
            [Connection::PARAM_INT_ARRAY]
        );
        foreach ($rows as $row) {
            $target[(int) $row['site_id']][(int) $row['user_id']] = $row['can_manage']
                ? SitePermission::ROLE_ADMIN
                : SitePermission::ROLE_VIEWER;
        }
        $current = [];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT site_id, user_id, role FROM site_permission WHERE site_id IN (?)',
            [$siteIds],
            [Connection::PARAM_INT_ARRAY]
        );
        foreach ($rows as $row) {
            $current[(int) $row['site_id']][(int) $row['user_id']] = $row['role'];
        }
        foreach ($siteIds as $siteId) {
            $want = $target[$siteId] ?? [];
            $have = $current[$siteId] ?? [];
            if ($add = array_diff_key($want, $have)) {
                $diff->permissionsToAdd[$siteId] = $add;
            }
            $change = [];
            foreach (array_intersect_key($want, $have) as $userId => $role) {
                if ($have[$userId] !== $role) {
                    $change[$userId] = $role;
                }
            }
            if ($change) {
                $diff->permissionsToChange[$siteId] = $change;
            }
            if ($remove = array_keys(array_diff_key($have, $want))) {
                $diff->permissionsToRemove[$siteId] = $remove;
            }
        }
    }

    /**
     * @param ProjectionDiff $diff
     * @param int[] $userIds
     */
    private function planDefaultItemSites(ProjectionDiff $diff, array $userIds): void
    {
        if (!$userIds) {
            return;
        }
        // Current team: the membership with the greatest current_rank,
        // ties broken by the one joined first.
        $currentTeam = [];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT user_id, team_id FROM team_user WHERE user_id IN (?) ORDER BY user_id, current_rank DESC, id',
            [$userIds],
            [Connection::PARAM_INT_ARRAY]
        );
        foreach ($rows as $row) {
            $currentTeam[(int) $row['user_id']] ??= (int) $row['team_id'];
        }
        $teamSites = $currentTeam ? $this->pairs(
            'SELECT team_id, site_id FROM team_site WHERE team_id IN (?)',
            [array_values(array_unique($currentTeam))]
        ) : [];
        $current = [];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT user_id, value FROM user_setting WHERE id = ? AND user_id IN (?)',
            [self::DEFAULT_ITEM_SITES, $userIds],
            [\PDO::PARAM_STR, Connection::PARAM_INT_ARRAY]
        );
        foreach ($rows as $row) {
            $current[(int) $row['user_id']] = $this->sortedIds((array) json_decode($row['value'], true));
        }
        foreach ($userIds as $userId) {
            $want = isset($currentTeam[$userId]) ? $this->sortedIds($teamSites[$currentTeam[$userId]] ?? []) : [];
            $have = $current[$userId] ?? [];
            if ($want !== $have) {
                $diff->defaultItemSites[$userId] = $want;
            }
        }
    }

    private function applyItemSites(ProjectionDiff $diff): void
    {
        $uow = $this->entityManager->getUnitOfWork();
        $insert = [];
        foreach ($diff->itemSitesToAdd + $diff->itemSitesToRemove as $itemId => $unused) {
            $add = $diff->itemSitesToAdd[$itemId] ?? [];
            $remove = $diff->itemSitesToRemove[$itemId] ?? [];
            $item = $uow->tryGetById($itemId, Resource::class);
            if ($item instanceof Item) {
                // Match sites by id, not by key: Item::$sites is indexed by
                // site id when loaded, but add() appends integer keys.
                $sites = $item->getSites();
                foreach ($sites->toArray() as $site) {
                    if (in_array($site->getId(), $remove, true)) {
                        $sites->removeElement($site);
                    }
                }
                foreach ($add as $siteId) {
                    $sites->set($siteId, $this->entityManager->getReference(Site::class, $siteId));
                }
                continue;
            }
            if ($remove) {
                $this->connection->executeStatement(
                    'DELETE FROM item_site WHERE item_id = ? AND site_id IN (?)',
                    [$itemId, $remove],
                    [\PDO::PARAM_INT, Connection::PARAM_INT_ARRAY]
                );
            }
            foreach ($add as $siteId) {
                $insert[] = [$itemId, $siteId];
            }
        }
        $this->insertRows('item_site', ['item_id', 'site_id'], $insert);
    }

    private function applyPermissions(ProjectionDiff $diff): void
    {
        $uow = $this->entityManager->getUnitOfWork();
        $siteIds = array_unique(array_merge(
            array_keys($diff->permissionsToAdd),
            array_keys($diff->permissionsToChange),
            array_keys($diff->permissionsToRemove)
        ));
        $insert = [];
        foreach ($siteIds as $siteId) {
            $add = $diff->permissionsToAdd[$siteId] ?? [];
            $change = $diff->permissionsToChange[$siteId] ?? [];
            $remove = $diff->permissionsToRemove[$siteId] ?? [];
            $site = $uow->tryGetById($siteId, Site::class);
            if ($site instanceof Site) {
                $this->applyPermissionsToManagedSite($site, $add, $change, $remove);
                continue;
            }
            if ($remove) {
                $this->connection->executeStatement(
                    'DELETE FROM site_permission WHERE site_id = ? AND user_id IN (?)',
                    [$siteId, $remove],
                    [\PDO::PARAM_INT, Connection::PARAM_INT_ARRAY]
                );
            }
            foreach ($change as $userId => $role) {
                $this->connection->update('site_permission', ['role' => $role], ['site_id' => $siteId, 'user_id' => $userId]);
            }
            foreach ($add as $userId => $role) {
                $insert[] = [$siteId, $userId, $role];
            }
        }
        $this->insertRows('site_permission', ['site_id', 'user_id', 'role'], $insert);
    }

    /**
     * @param Site $site
     * @param array<int, string> $add
     * @param array<int, string> $change
     * @param int[] $remove
     */
    private function applyPermissionsToManagedSite(Site $site, array $add, array $change, array $remove): void
    {
        $permissions = $site->getSitePermissions();
        foreach ($permissions as $permission) {
            $userId = $permission->getUser()->getId();
            if (in_array($userId, $remove, true)) {
                $permissions->removeElement($permission);
                $this->entityManager->remove($permission);
            } elseif (isset($change[$userId])) {
                $permission->setRole($change[$userId]);
            }
        }
        foreach ($add as $userId => $role) {
            $permission = new SitePermission();
            $permission->setSite($site);
            $permission->setUser($this->entityManager->getReference(User::class, $userId));
            $permission->setRole($role);
            $this->entityManager->persist($permission);
            $permissions->add($permission);
        }
    }

    /**
     * Inserts rows in multi-row statements.
     *
     * @param string $table
     * @param string[] $columns
     * @param array<int, array<int, int|string>> $rows
     */
    private function insertRows(string $table, array $columns, array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '(' . implode(', ', array_fill(0, count($columns), '?')) . ')'));
            $this->connection->executeStatement(
                sprintf('INSERT INTO %s (%s) VALUES %s', $table, implode(', ', $columns), $placeholders),
                array_merge(...$chunk)
            );
        }
    }

    private function mark(string $kind, ?int $id): void
    {
        if ($id) {
            $this->pending[$kind][$id] = true;
        }
    }

    private function idOf(?EntityInterface $entity): ?int
    {
        return $entity ? $entity->getId() : null;
    }

    /**
     * @param string $sql
     * @param array $params Arrays are bound as integer lists.
     * @return int[]
     */
    private function ids(string $sql, array $params = []): array
    {
        $types = array_map(fn ($param) => is_array($param) ? Connection::PARAM_INT_ARRAY : \PDO::PARAM_INT, $params);
        return array_map('intval', $this->connection->fetchFirstColumn($sql, $params, $types));
    }

    /**
     * Returns the given ids that still exist in a table.
     *
     * @param string $table
     * @param int[] $ids
     * @return int[]
     */
    private function existing(string $table, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        return $ids ? $this->ids(sprintf('SELECT id FROM `%s` WHERE id IN (?)', $table), [$ids]) : [];
    }

    /**
     * Runs a two-column query and groups the second column by the first.
     *
     * @param string $sql
     * @param array $params Arrays are bound as integer lists.
     * @return array<int, int[]>
     */
    private function pairs(string $sql, array $params): array
    {
        $types = array_map(fn ($param) => is_array($param) ? Connection::PARAM_INT_ARRAY : \PDO::PARAM_INT, $params);
        $grouped = [];
        foreach ($this->connection->fetchAllNumeric($sql, $params, $types) as [$key, $value]) {
            $grouped[(int) $key][] = (int) $value;
        }
        return $grouped;
    }

    /**
     * @param array $ids
     * @return int[]
     */
    private function sortedIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        return $ids;
    }
}
