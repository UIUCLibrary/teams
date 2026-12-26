<?php

namespace Teams\View\Helper;

use Laminas\View\Helper\AbstractHelper;
use Omeka\Entity\User;
use Teams\Service\TeamPermissionChecker;

/**
 * View bridge to the team permission checker.
 *
 * Holds no rules: it passes the view's current identity to
 * TeamPermissionChecker and returns its answer, so templates ask
 * "may the current user do this?" without duplicating the policy.
 */
class TeamPermission extends AbstractHelper
{
    public function __construct(private TeamPermissionChecker $checker)
    {
    }

    /**
     * Says whether the current view identity may perform the action.
     *
     * @param string $action The action (add, update, delete; create is accepted as add).
     * @param string $domain The domain (resource, site, team, team_user, role and aliases).
     * @param int|null $teamId The team id, or null for the current team.
     * @return bool Whether the action is allowed; false when nobody is logged in.
     */
    public function isAllowed(string $action, string $domain, ?int $teamId = null): bool
    {
        $identity = $this->getView()->identity();
        if (!$identity instanceof User) {
            return false;
        }
        return $this->checker->isAllowed($identity, $action, $domain, $teamId);
    }
}
