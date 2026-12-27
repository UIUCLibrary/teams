<?php
namespace Teams\Service;

use Doctrine\DBAL\Connection;
use Omeka\Entity\User;

/**
 * The single place that answers "may user U do action A in domain D for
 * team T?".
 *
 * The policy is one data table (RULES): each domain/action cell names
 * either a boolean flag column on team_role or the sentinel rule
 * global_admin, which only a vanilla global_admin may satisfy. Aliases
 * (create for add, the team_* resource and site domain spellings) are
 * normalised before validation, so callers may keep their historical
 * vocabulary while the checker itself stays small.
 *
 * Membership and role flags are read through the database connection,
 * not the API or the entity manager: team-user searches are ACL-restricted
 * to global admins, yet every member must be answerable. The connection
 * is reached only from the two private read helpers below.
 */
final class TeamPermissionChecker
{
    /**
     * The actions accepted after alias normalisation.
     */
    public const ACTIONS = ['add', 'update', 'delete'];

    /**
     * The domains accepted after alias normalisation.
     */
    public const DOMAINS = ['resource', 'site', 'team', 'team_user', 'role'];

    /**
     * The approved policy table, cell for cell.
     *
     * Each cell is either a boolean flag column on team_role or the
     * sentinel rule global_admin (no team-role flag grants it).
     */
    private const RULES = [
        'resource' => [
            'add' => 'can_add_items',
            'update' => 'can_modify_resources',
            'delete' => 'can_delete_resources',
        ],
        'site' => [
            'add' => 'can_administer_sites',
            'update' => 'can_administer_sites',
            'delete' => 'can_administer_sites',
        ],
        'team' => [
            'add' => 'global_admin',
            'update' => 'can_administer_team',
            'delete' => 'global_admin',
        ],
        'team_user' => [
            'add' => 'can_administer_team',
            'update' => 'can_administer_team',
            'delete' => 'can_administer_team',
        ],
        'role' => [
            'add' => 'global_admin',
            'update' => 'global_admin',
            'delete' => 'global_admin',
        ],
    ];

    /**
     * Action aliases, normalised before validation.
     */
    private const ACTION_ALIASES = [
        'create' => 'add',
    ];

    /**
     * Domain aliases, normalised before validation.
     */
    private const DOMAIN_ALIASES = [
        'team_resource' => 'resource',
        'team_resource_template' => 'resource',
        'team_asset' => 'resource',
        'team-resource' => 'resource',
        'team-resource-template' => 'resource',
        'team-asset' => 'resource',
        'team_site' => 'site',
        'team-site' => 'site',
    ];

    public function __construct(private Connection $connection)
    {
    }

    /**
     * Says whether the user may perform the action in the domain for the team.
     *
     * Evaluation order: normalise aliases, validate, then the global-admin
     * bypass (no membership lookup), then resolve the team (the explicit id
     * when positive, otherwise the user's current team: the membership with
     * the greatest current_rank, ties broken by the lowest team_user.id),
     * then the membership and its role flags, then the rule. A global_admin
     * rule is denied to everyone who is not a vanilla global admin; a flag
     * rule is the truthy value of that flag (NULL or absent reads as false).
     *
     * Args:
     *   User $user: The user asking.
     *   string $action: The action; "create" normalises to "add".
     *   string $domain: The domain; team_* resource and site spellings
     *       normalise to "resource" and "site".
     *   ?int $teamId: The team to ask about, or null (or 0) for the user's
     *       current team.
     *
     * Returns:
     *   bool: Whether the action is allowed.
     *
     * Throws:
     *   \InvalidArgumentException: When the action or domain is not valid
     *       after alias normalisation.
     */
    public function isAllowed(User $user, string $action, string $domain, ?int $teamId = null): bool
    {
        $action = self::ACTION_ALIASES[$action] ?? $action;
        $domain = self::DOMAIN_ALIASES[$domain] ?? $domain;

        if (!in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException(
                sprintf('"%s" not a valid action for TeamPermissionChecker.', $action)
            );
        }
        if (!in_array($domain, self::DOMAINS, true)) {
            throw new \InvalidArgumentException(
                sprintf('"%s" not a valid domain for TeamPermissionChecker.', $domain)
            );
        }

        // Only a vanilla global_admin satisfies a global_admin rule; no
        // team-role flag grants it, and members never need a lookup.
        if ($user->getRole() === 'global_admin') {
            return true;
        }

        $teamId = $this->resolveTeamId($user, $teamId);
        if ($teamId === null) {
            return false;
        }

        $flags = $this->roleFlags($user->getId(), $teamId);
        if ($flags === null) {
            return false;
        }

        $rule = self::RULES[$domain][$action];
        if ($rule === 'global_admin') {
            return false;
        }
        return (bool) ($flags[$rule] ?? false);
    }

    /**
     * Resolves the team id the check applies to.
     *
     * The explicit id when it is a positive int; otherwise the user's
     * current team: the membership with the greatest current_rank, ties
     * broken by the lowest team_user.id (first joined).
     *
     * Args:
     *   User $user: The user asking.
     *   ?int $teamId: The explicitly requested team id, if any.
     *
     * Returns:
     *   ?int: The team id, or null without any membership.
     */
    private function resolveTeamId(User $user, ?int $teamId): ?int
    {
        if ($teamId !== null && $teamId > 0) {
            return $teamId;
        }
        return $this->currentTeamId($user->getId());
    }

    /**
     * Reads the user's current team id without writing.
     *
     * The membership with the greatest current_rank wins; ties are broken
     * by the team joined first.
     *
     * Args:
     *   int $userId: The user id.
     *
     * Returns:
     *   ?int: The team id, or null without a membership.
     */
    private function currentTeamId(int $userId): ?int
    {
        $teamId = $this->connection->fetchOne(
            'SELECT team_id FROM team_user WHERE user_id = ? ORDER BY current_rank DESC, id ASC LIMIT 1',
            [$userId]
        );
        return $teamId === false ? null : (int) $teamId;
    }

    /**
     * Reads the boolean flags of the user's role in the team.
     *
     * Args:
     *   int $userId: The user id.
     *   int $teamId: The team id.
     *
     * Returns:
     *   ?array: The flag columns keyed by column name, or null when the
     *       user has no membership in the team. A membership without a
     *       role reads as all-null flags.
     */
    private function roleFlags(int $userId, int $teamId): ?array
    {
        $flags = $this->connection->fetchAssociative(
            'SELECT r.can_administer_team, r.can_administer_sites, r.can_add_items,'
                . ' r.can_modify_resources, r.can_delete_resources'
                . ' FROM team_user tu'
                . ' LEFT JOIN team_role r ON r.id = tu.role_id'
                . ' WHERE tu.user_id = ? AND tu.team_id = ?',
            [$userId, $teamId]
        );
        return $flags === false ? null : $flags;
    }
}
