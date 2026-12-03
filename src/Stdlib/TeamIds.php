<?php

namespace Teams\Stdlib;

/**
 * Pure helpers for working with lists of team ids.
 */
final class TeamIds
{
    private function __construct()
    {
    }

    /**
     * Computes which team ids were added and removed on a team-selection form
     * field, by comparing the ids a resource is currently associated with
     * against the ids submitted in the request.
     *
     * Args:
     *     existingTeamIds: Team ids the resource is currently associated
     *         with.
     *     submittedTeamIds: Team ids submitted by the form. `null` is treated
     *         as an empty selection, since a resource is not required to be
     *         associated with any team and unchecking every option in a
     *         multi-select submits no value at all.
     *
     * Returns:
     *     A [addedTeamIds, removedTeamIds] tuple, both re-indexed.
     *
     * @param array $existingTeamIds Team ids the resource is currently associated with.
     * @param array|null $submittedTeamIds Team ids submitted by the form, or null for none.
     * @return array{0: array, 1: array} A re-indexed [addedTeamIds, removedTeamIds] tuple.
     */
    public static function diff(array $existingTeamIds, ?array $submittedTeamIds): array
    {
        $submittedTeamIds ??= [];

        return [
            array_values(array_diff($submittedTeamIds, $existingTeamIds)),
            array_values(array_diff($existingTeamIds, $submittedTeamIds)),
        ];
    }

    /**
     * Normalises a request value into a list of team ids.
     *
     * Request keys such as `add_team` may carry a single team id or a list of
     * team ids depending on the form.
     *
     * Returns:
     *     The value unchanged when it is an array, otherwise the value
     *     wrapped in an array.
     *
     * @param mixed $value A request value that may be one team id or a list of them.
     * @return array The value as a list of team ids.
     */
    public static function fromRequestValue($value): array
    {
        return is_array($value) ? $value : [$value];
    }
}
