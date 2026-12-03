<?php
namespace TeamsTest;

/**
 * Team role permission flag sets for fixtures.
 */
final class TeamRolePermissions
{
    /**
     * Grants every Teams capability.
     */
    public const ALL = [
        'can_add_users' => 1,
        'can_add_items' => 1,
        'can_add_itemsets' => 1,
        'can_modify_resources' => 1,
        'can_delete_resources' => 1,
        'can_add_site_pages' => 1,
    ];

    /**
     * Grants no Teams capability.
     */
    public const NONE = [
        'can_add_users' => 0,
        'can_add_items' => 0,
        'can_add_itemsets' => 0,
        'can_modify_resources' => 0,
        'can_delete_resources' => 0,
        'can_add_site_pages' => 0,
    ];
}
