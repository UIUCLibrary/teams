<?php
namespace Teams\Service;

use Doctrine\DBAL\Connection;
use Omeka\Api\Exception\PermissionDeniedException;
use Omeka\Api\Manager as ApiManager;
use Teams\Stdlib\TeamIds;

/**
 * The single place that adds and removes a resource's team memberships.
 *
 * Owns every write to the team join tables (team_resource,
 * team_resource_template, team_site): creates and deletes go through the
 * API manager, so the Teams adapters keep enforcing permissions on
 * create, and deletes are checked here first, because
 * TeamSiteAdapter::delete() has no authority check of its own. Reads go
 * through the database connection, never the entity manager.
 *
 * Assets (team_asset) are deliberately out of scope: there is no
 * team-asset API adapter, so asset memberships are handled separately.
 *
 * Registered non-shared (see config/module.config.php) because it holds
 * the request-scoped TeamContext.
 */
final class TeamMembershipService
{
    /**
     * Join domain map: request/domain key => [table, column, API resource name].
     */
    private const JOINS = [
        'resource' => ['team_resource', 'resource_id', 'team-resource'],
        'resource_template' => ['team_resource_template', 'resource_template_id', 'team-resource-template'],
        'site' => ['team_site', 'site_id', 'team-site'],
    ];

    /**
     * The identifier key each join API resource expects for the resource id.
     *
     * Note the hyphen: TeamResourceTemplateAdapter::create() reads
     * "resource-template", not "resource_template".
     */
    private const ID_FIELDS = [
        'resource' => 'resource',
        'resource_template' => 'resource-template',
        'site' => 'site',
    ];

    public function __construct(
        private ApiManager $api,
        private TeamContext $context,
        private TeamPermissionChecker $permissions,
        private Connection $connection,
    ) {
    }

    /**
     * Gets the team ids submitted under the first present request key.
     *
     * Args:
     *   array $content: The request or form content.
     *   string ...$keys: Request keys to check, in priority order; the
     *       first key present in the content wins.
     *
     * Returns:
     *   int[]: The team ids, empty when none of the keys is present.
     */
    public function requestedTeamIds(array $content, string ...$keys): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $content)) {
                return array_map('intval', TeamIds::fromRequestValue($content[$key]));
            }
        }
        return [];
    }

    /**
     * Gets the team ids for a resource being created.
     *
     * An explicitly submitted key wins — even an empty one, which means
     * "no team" — otherwise the user's current team applies.
     *
     * Args:
     *   array $content: The request or form content.
     *   string ...$keys: Request keys to check, in priority order.
     *
     * Returns:
     *   int[]: The team ids, empty when no key is present and the user
     *       has no current team.
     */
    public function teamIdsForNewResource(array $content, string ...$keys): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $content)) {
                return $this->requestedTeamIds($content, ...$keys);
            }
        }
        $currentTeamId = $this->context->currentTeamId();
        return $currentTeamId === null ? [] : [$currentTeamId];
    }

    /**
     * Adds the resource to each team.
     *
     * The API adapters enforce the current user's permission on create;
     * a denial surfaces as PermissionDeniedException. For items, the
     * item's media are attached too, one join row per media and team.
     *
     * Args:
     *   string $domain: A join domain ("resource", "resource_template"
     *       or "site").
     *   int $id: The resource id.
     *   array $teamIds: The team ids to attach; non-positive values are
     *       ignored and duplicates collapse.
     *   bool $withMedia: Also attach the item's media (resource domain
     *       only).
     *
     * Returns:
     *   int[]: The unique team ids attached, in input order.
     *
     * Throws:
     *   \InvalidArgumentException: When the domain is not a join domain.
     *   PermissionDeniedException: When the API denies a create.
     */
    public function attachTeams(string $domain, int $id, array $teamIds, bool $withMedia = true): array
    {
        [, , $apiResource] = $this->joinFor($domain);
        $teamIds = $this->normalizeTeamIds($teamIds);
        $idField = self::ID_FIELDS[$domain];
        $mediaIds = $domain === 'resource' && $withMedia && $teamIds !== []
            ? $this->mediaIds($id)
            : [];
        foreach ($teamIds as $teamId) {
            foreach (array_merge([$id], $mediaIds) as $resourceId) {
                $this->api->create($apiResource, ['team' => $teamId, $idField => $resourceId]);
            }
        }
        return $teamIds;
    }

    /**
     * Removes the resource from each team.
     *
     * Unlike creates, deletes are checked here first: the current user
     * must be allowed to delete in the domain for every team, or nothing
     * is removed. For items, the item's media are detached too.
     *
     * The adapters read the join identifiers from different arguments —
     * TeamSiteAdapter::delete() from the request id, the resource and
     * resource template adapters from the request data — so the delete
     * call shape differs by domain (see deleteJoin()).
     *
     * Args:
     *   string $domain: A join domain ("resource", "resource_template"
     *       or "site").
     *   int $id: The resource id.
     *   array $teamIds: The team ids to detach; non-positive values are
     *       ignored and duplicates collapse.
     *   bool $withMedia: Also detach the item's media (resource domain
     *       only).
     *
     * Returns:
     *   int[]: The unique team ids removed, in input order.
     *
     * Throws:
     *   \InvalidArgumentException: When the domain is not a join domain.
     *   PermissionDeniedException: When there is no current user, or the
     *       current user may not delete in the domain for a team.
     */
    public function detachTeams(string $domain, int $id, array $teamIds, bool $withMedia = true): array
    {
        [, , $apiResource] = $this->joinFor($domain);
        $teamIds = $this->normalizeTeamIds($teamIds);
        $idField = self::ID_FIELDS[$domain];
        $user = $this->context->currentUser();
        $checkDomain = $domain === 'site' ? 'site' : 'resource';
        foreach ($teamIds as $teamId) {
            if ($user === null
                || !$this->permissions->isAllowed($user, 'delete', $checkDomain, $teamId)
            ) {
                throw new PermissionDeniedException(sprintf(
                    'Permission denied for the current user to remove team_id = %1$s.',
                    $teamId
                ));
            }
        }
        $mediaIds = $domain === 'resource' && $withMedia && $teamIds !== []
            ? $this->mediaIds($id)
            : [];
        foreach ($teamIds as $teamId) {
            $this->deleteJoin($apiResource, $domain, ['team' => $teamId, $idField => $id]);
            foreach ($mediaIds as $mediaId) {
                $this->deleteJoin($apiResource, $domain, ['team' => $teamId, $idField => $mediaId]);
            }
        }
        return $teamIds;
    }

    /**
     * Deletes one join row through the API.
     *
     * TeamSiteAdapter::delete() reads the identifiers from the request id
     * (the second argument of ApiManager::delete()); TeamResourceAdapter
     * and TeamResourceTemplateAdapter read them from the request data
     * (the third argument), so the shape differs by domain.
     *
     * @param string $apiResource The join API resource name.
     * @param string $domain The join domain.
     * @param array $identifiers The team and resource identifiers.
     */
    private function deleteJoin(string $apiResource, string $domain, array $identifiers): void
    {
        if ($domain === 'site') {
            $this->api->delete($apiResource, $identifiers);
        } else {
            $this->api->delete($apiResource, [], $identifiers);
        }
    }

    /**
     * Sets the resource's team memberships to exactly the given teams.
     *
     * A null team list means "no teams": every existing membership is
     * removed. Only the difference is written — teams already attached
     * are left alone.
     *
     * Args:
     *   string $domain: A join domain ("resource", "resource_template"
     *       or "site").
     *   int $id: The resource id.
     *   array|null $teamIds: The wanted team ids, or null for none.
     *   bool $withMedia: Also move the item's media (resource domain
     *       only).
     *
     * Returns:
     *   array{added: int[], removed: int[]}: The computed team lists.
     *
     * Throws:
     *   \InvalidArgumentException: When the domain is not a join domain.
     *   PermissionDeniedException: As detachTeams().
     */
    public function setTeams(string $domain, int $id, ?array $teamIds, bool $withMedia = true): array
    {
        [$table, $column] = $this->joinFor($domain);
        $wanted = $this->normalizeTeamIds($teamIds ?? []);
        $existing = array_map('intval', $this->connection->fetchFirstColumn(
            sprintf('SELECT team_id FROM %s WHERE %s = ?', $table, $column),
            [$id]
        ));
        [$added, $removed] = TeamIds::diff($existing, $wanted);
        $this->detachTeams($domain, $id, $removed, $withMedia);
        $this->attachTeams($domain, $id, $added, $withMedia);
        return ['added' => $added, 'removed' => $removed];
    }

    /**
     * Resolves a domain to its join table, id column and API resource.
     *
     * @return array{0: string, 1: string, 2: string}
     * @throws \InvalidArgumentException When the domain is not a join domain.
     */
    private function joinFor(string $domain): array
    {
        if (!isset(self::JOINS[$domain])) {
            throw new \InvalidArgumentException(
                sprintf('"%s" not a valid team membership domain for TeamMembershipService.', $domain)
            );
        }
        return self::JOINS[$domain];
    }

    /**
     * Normalises a team id list: unique positive ints, in input order.
     *
     * @return int[]
     */
    private function normalizeTeamIds(array $teamIds): array
    {
        $normalized = [];
        foreach ($teamIds as $teamId) {
            $teamId = (int) $teamId;
            if ($teamId > 0) {
                $normalized[$teamId] = $teamId;
            }
        }
        return array_values($normalized);
    }

    /**
     * Reads the ids of an item's media, lowest first.
     *
     * @return int[]
     */
    private function mediaIds(int $itemId): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT id FROM media WHERE item_id = ? ORDER BY id',
            [$itemId]
        ));
    }
}
