<?php
namespace Teams\Service;

use Doctrine\DBAL\Connection;
use Omeka\Api\Manager as ApiManager;

/**
 * The single place that changes a user's team memberships, switches
 * their current team and finds or creates their personal team.
 *
 * Built on the derived current-team model: the current team is the
 * membership with the highest team_user.current_rank (ties broken by
 * the lowest id), so reading it never writes. Membership writes go
 * through the API manager, so the team-user adapter keeps enforcing
 * permissions and the transactional API manager and core projection
 * sync run as usual; reads go through the database connection, never
 * the entity manager.
 *
 * Permission checks stay with the callers and the adapters: the
 * team-user adapter checks TeamPermissionChecker on create, and the
 * service itself decides nothing about permissions.
 */
final class TeamUserService
{
    public function __construct(
        private ApiManager $api,
        private Connection $connection,
    ) {
    }

    /**
     * Gets the user's current team id.
     *
     * The current team is the membership with the highest current_rank;
     * ties are broken by the lowest membership id. Never writes.
     *
     * Args:
     *   int $userId: The user id.
     *
     * Returns:
     *   int|null: The current team id, or null when the user has no
     *       memberships.
     */
    public function currentTeamId(int $userId): ?int
    {
        $teamId = $this->connection->fetchOne(
            'SELECT team_id FROM team_user WHERE user_id = ? ORDER BY current_rank DESC, id ASC LIMIT 1',
            [$userId]
        );
        return $teamId === false ? null : (int) $teamId;
    }

    /**
     * Makes one of the user's teams the current team.
     *
     * Marks the membership current through the API, so the adapter's
     * hydrate raises its current_rank to MAX + 1 and the projection
     * re-syncs the default item sites.
     *
     * Args:
     *   int $userId: The user id.
     *   int $teamId: The team to make current.
     *
     * Returns:
     *   bool: True when the team was made current, false when the user
     *       is not a member of the team (no API call is made).
     */
    public function setCurrentTeam(int $userId, int $teamId): bool
    {
        $isMember = $this->connection->fetchOne(
            'SELECT 1 FROM team_user WHERE user_id = ? AND team_id = ?',
            [$userId, $teamId]
        );
        if ($isMember === false) {
            return false;
        }
        $this->api->update('team-user', ['team' => $teamId, 'user' => $userId], ['o:current' => true]);
        return true;
    }

    /**
     * Sets the user's team memberships to exactly the given teams.
     *
     * Only the difference is written: memberships that keep the same
     * role are left alone, new memberships are created, existing ones
     * with a changed role are updated, and teams dropped from the map
     * are removed. When a default team is given and survives in the
     * map, it is made current afterwards.
     *
     * Does not touch the personal-team -1 sentinel or create teams:
     * callers resolve submitted team ids before calling. An empty map
     * removes every membership of the user.
     *
     * Args:
     *   int $userId: The user id.
     *   array $roleIdByTeamId: Maps team id to role id.
     *   int|null $defaultTeamId: The team to make current when it is
     *       in the map, or null to leave the current team alone.
     *
     * Returns:
     *   array{added: int[], removed: int[], updated: int[]}: The team
     *       ids written, as sorted lists.
     */
    public function setMemberships(int $userId, array $roleIdByTeamId, ?int $defaultTeamId = null): array
    {
        $wanted = [];
        foreach ($roleIdByTeamId as $teamId => $roleId) {
            $wanted[(int) $teamId] = (int) $roleId;
        }
        $existing = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT team_id, role_id FROM team_user WHERE user_id = ?',
            [$userId]
        ) as $row) {
            $existing[(int) $row['team_id']] = (int) $row['role_id'];
        }
        $removed = [];
        $added = [];
        $updated = [];
        foreach (array_keys($existing) as $teamId) {
            if (!isset($wanted[$teamId])) {
                $this->api->delete('team-user', ['team' => $teamId, 'user' => $userId]);
                $removed[] = $teamId;
            }
        }
        foreach ($wanted as $teamId => $roleId) {
            if (!isset($existing[$teamId])) {
                $this->api->create('team-user', ['team' => $teamId, 'user' => $userId, 'role' => $roleId]);
                $added[] = $teamId;
            } elseif ($existing[$teamId] !== $roleId) {
                $this->api->update('team-user', ['team' => $teamId, 'user' => $userId], ['role' => $roleId]);
                $updated[] = $teamId;
            }
        }
        sort($added);
        sort($removed);
        sort($updated);
        if ($defaultTeamId !== null && isset($wanted[$defaultTeamId])) {
            $this->setCurrentTeam($userId, $defaultTeamId);
        }
        return ['added' => $added, 'removed' => $removed, 'updated' => $updated];
    }

    /**
     * Gets the user's current team id, guaranteeing a non-null result
     * for a user with memberships.
     *
     * Under the derived rank model a user with memberships always has a
     * current team, so this never writes: it is the post-condition
     * callers invoke after membership changes, and the ADR-018
     * replacement for the old write-on-read self-heal.
     *
     * Args:
     *   int $userId: The user id.
     *
     * Returns:
     *   int|null: The current team id, or null when the user has no
     *       memberships.
     */
    public function ensureCurrentTeam(int $userId): ?int
    {
        return $this->currentTeamId($userId);
    }

    /**
     * Gets the id of the user's personal team, creating it when missing.
     *
     * The personal team is the team named "<user name>'s team". It is
     * created through the API when absent; memberships are not created
     * here — callers add the user to the team themselves.
     *
     * Args:
     *   string $userName: The user name the personal team is named for.
     *
     * Returns:
     *   int: The personal team id.
     */
    public function personalTeam(string $userName): int
    {
        $teamName = sprintf("%s's team", $userName);
        $teamId = $this->connection->fetchOne('SELECT id FROM team WHERE name = ?', [$teamName]);
        if ($teamId !== false) {
            return (int) $teamId;
        }
        return (int) $this->api->create('team', [
            'o:name' => $teamName,
            'o:description' => sprintf('A team automatically generated for new user %s', $userName),
        ])->getContent()->getId();
    }
}
