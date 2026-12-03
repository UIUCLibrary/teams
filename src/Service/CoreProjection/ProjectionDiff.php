<?php
namespace Teams\Service\CoreProjection;

/**
 * Changes to team-derived core state, as computed by CoreProjectionSync.
 *
 * Produced by CoreProjectionSync::plan() without writing anything, so it
 * doubles as the dry-run preview of a change (ADR-017).
 */
class ProjectionDiff
{
    /**
     * @var array<int, int[]> Item id => site ids to add.
     */
    public array $itemSitesToAdd = [];

    /**
     * @var array<int, int[]> Item id => site ids to remove.
     */
    public array $itemSitesToRemove = [];

    /**
     * @var array<int, array<int, string>> Site id => [user id => role] to create.
     */
    public array $permissionsToAdd = [];

    /**
     * @var array<int, array<int, string>> Site id => [user id => new role].
     */
    public array $permissionsToChange = [];

    /**
     * @var array<int, int[]> Site id => user ids whose permission is removed.
     */
    public array $permissionsToRemove = [];

    /**
     * @var array<int, int[]> User id => new default item site ids.
     */
    public array $defaultItemSites = [];

    public function isEmpty(): bool
    {
        return !$this->itemSitesToAdd
            && !$this->itemSitesToRemove
            && !$this->permissionsToAdd
            && !$this->permissionsToChange
            && !$this->permissionsToRemove
            && !$this->defaultItemSites;
    }

    /**
     * Returns counts of each kind of change, for logs and previews.
     *
     * @return array<string, int>
     */
    public function summary(): array
    {
        $count = fn (array $byKey) => array_sum(array_map('count', $byKey));
        return [
            'item_sites_added' => $count($this->itemSitesToAdd),
            'item_sites_removed' => $count($this->itemSitesToRemove),
            'permissions_added' => $count($this->permissionsToAdd),
            'permissions_changed' => $count($this->permissionsToChange),
            'permissions_removed' => $count($this->permissionsToRemove),
            'default_item_sites_changed' => count($this->defaultItemSites),
        ];
    }
}
