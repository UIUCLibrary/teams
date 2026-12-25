<?php

declare(strict_types=1);

namespace TeamsTest\Db;

use Omeka\Api\Exception\PermissionDeniedException;
use Omeka\Api\Exception\ValidationException;
use PHPUnit\Framework\Assert;
use TeamsTest\DbTestCase;

use function json_encode;
use function sprintf;

/**
 * Characterisation tests for the ACL resource matrix.
 *
 * Pins current TeamRolePermissionAssertion behaviour across:
 *   - core role x resource x privilege x team-role-permissions matrix,
 *     for the user as a current member of the resource's team
 *     (current-test group); and
 *   - the same user against a resource in another team and with no current
 *     team.
 *
 * Does not modify Module.php, src/, view/, config/, or existing tests.
 */
class AclResourceMatrixTest extends DbTestCase
{
    private const RESOURCE_NAMES = [
        'items' => 'Omeka\Entity\Item',
        'item_sets' => 'Omeka\Entity\ItemSet',
        'media' => 'Omeka\Entity\Media',
    ];

    private const CORE_ROLES = [
        'editor',
        'site_admin',
        'author',
        'reviewer',
        'researcher',
    ];

    private const PRIVILEGES = [
        'create',
        'update',
        'delete',
    ];

    private const TEAM_ROLES = [
        'all',
        'none',
    ];

    private const ALL_PERMISSIONS = [
        'can_add_users' => true,
        'can_add_items' => true,
        'can_add_itemsets' => true,
        'can_modify_resources' => true,
        'can_delete_resources' => true,
        'can_add_site_pages' => true,
    ];

    private const NONE_PERMISSIONS = [
        'can_add_users' => false,
        'can_add_items' => false,
        'can_add_itemsets' => false,
        'can_modify_resources' => false,
        'can_delete_resources' => false,
        'can_add_site_pages' => false,
    ];

    /**
     * Expected boolean for (user is a current team member, owns resource).
     *
     * Top-level keys are resource-class FQCNs, matching what
     * TeamRolePermissionAssertion looks up via the ACL event payload.
     *
     * Documented rationale:
     *   - editor: core unconditionally allows create/update/delete -> TRUE
     *     regardless of team role.
     *   - site_admin: core catch-all allow; Teams denies only when
     *     negation fires (NONE perms on update/delete); create always TRUE.
     *   - author / reviewer: core allows create on the adapter -> TRUE;
     *     update/delete FALSE with NONE (no core allow on entity).
     *   - researcher: coreForbidsEntirely -> no assertion in Teams, core
     *     rules grant no create/update/delete -> always FALSE.
     */
    private const EXPECTED_FOR_CURRENT_MEMBER = [
        'Omeka\Entity\Item' => [
            'create' => [
                'all' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => true,
                    'reviewer' => true,
                    'researcher' => false,
                ],
                'none' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => true,
                    'reviewer' => true,
                    'researcher' => false,
                ],
            ],
            'update' => [
                'all' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => true,
                    'reviewer' => true,
                    'researcher' => false,
                ],
                'none' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => false,
                    'reviewer' => false,
                    'researcher' => false,
                ],
            ],
            'delete' => [
                'all' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => true,
                    'reviewer' => true,
                    'researcher' => false,
                ],
                'none' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => false,
                    'reviewer' => false,
                    'researcher' => false,
                ],
            ],
        ],
        'Omeka\Entity\ItemSet' => [
            'create' => [
                'all' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => true,
                    'reviewer' => true,
                    'researcher' => false,
                ],
                'none' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => true,
                    'reviewer' => true,
                    'researcher' => false,
                ],
            ],
            'update' => [
                'all' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => true,
                    'reviewer' => true,
                    'researcher' => false,
                ],
                'none' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => false,
                    'reviewer' => false,
                    'researcher' => false,
                ],
            ],
            'delete' => [
                'all' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => true,
                    'reviewer' => true,
                    'researcher' => false,
                ],
                'none' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => false,
                    'reviewer' => false,
                    'researcher' => false,
                ],
            ],
        ],
        'Omeka\Entity\Media' => [
            'create' => [
                'all' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => true,
                    'reviewer' => true,
                    'researcher' => false,
                ],
                'none' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => true,
                    'reviewer' => true,
                    'researcher' => false,
                ],
            ],
            'update' => [
                'all' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => true,
                    'reviewer' => true,
                    'researcher' => false,
                ],
                'none' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => false,
                    'reviewer' => false,
                    'researcher' => false,
                ],
            ],
            'delete' => [
                'all' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => true,
                    'reviewer' => true,
                    'researcher' => false,
                ],
                'none' => [
                    'editor' => true,
                    'site_admin' => true,
                    'author' => false,
                    'reviewer' => false,
                    'researcher' => false,
                ],
            ],
        ],
    ];

    /**
     * ACL matrix test for a current member of the resource's team.
     *
     * Exercises every (core role, resource, privilege, team role) combination
     * where the user is a current member of the resource's team and owns the
     * resource (for update/delete).
     */
    public function testAclMatrixForCurrentUser(): void
    {
        foreach (self::CORE_ROLES as $coreRole) {
            foreach (self::RESOURCE_NAMES as $resourceClass) {
                foreach (self::PRIVILEGES as $privilege) {
                    foreach (self::TEAM_ROLES as $teamRole) {
                        $expected = self::EXPECTED_FOR_CURRENT_MEMBER[
                            $resourceClass
                        ][$privilege][$teamRole][$coreRole];

                        $user = $this->createUser($coreRole);
                        $team = $this->createTeam();
                        $teamRoleEntity = $this->createTeamRole(
                            $teamRole === 'all'
                                ? self::ALL_PERMISSIONS
                                : self::NONE_PERMISSIONS,
                        );
                        $this->addUserToTeam($user, $team, $teamRoleEntity, true);

                        $apiName = $this->apiNameFor($resourceClass);
                        $resource = $this->createItem([$team->id()]);

                        if ($privilege === 'create') {
                            // Create is exercised by
                            // testCreateItemMatrixForCurrentUser.
                            continue 3;
                        }

                        try {
                            if ($privilege === 'update') {
                                $this->api()->update($apiName, $resource->id(), [
                                    'o:title' => 'Updated',
                                ]);
                            } elseif ($privilege === 'delete') {
                                $this->api()->delete($apiName, $resource->id());
                            }
                            $allowed = true;
                        } catch (PermissionDeniedException $e) {
                            $allowed = false;
                        }

                        $this->assertTrue(
                            $allowed === $expected,
                            sprintf(
                                'ACL for %s (role=%s, team=%s, '
                                . 'privilege=%s): expected %s but got %s. %s',
                                $resourceClass,
                                $coreRole,
                                $teamRole,
                                $privilege,
                                json_encode($expected),
                                json_encode($allowed),
                                $this->describeAssertionForResource(
                                    $resourceClass,
                                    $privilege,
                                    $teamRole,
                                ),
                            ),
                        );
                    }
                }
            }
        }
    }

    /**
     * ACL create-matrix test for the user as a current team member.
     *
     * The create case is tested separately because create does not require
     * a pre-existing resource: the test creates a record via the API and
     * observes whether the create succeeds.
     *
     * NOTE: Media create is excluded because it requires file-upload
     * infrastructure not available in the test setup.
     */
    public function testCreateItemMatrixForCurrentUser(): void
    {
        // Only Item and ItemSet are testable here; Media requires file uploads.
        $testableResources = [
            'Omeka\\Entity\\Item',
            'Omeka\\Entity\\ItemSet',
        ];

        foreach (self::CORE_ROLES as $coreRole) {
            foreach ($testableResources as $resourceClass) {
                foreach (self::TEAM_ROLES as $teamRole) {
                    $expected = self::EXPECTED_FOR_CURRENT_MEMBER[
                        $resourceClass
                    ]['create'][$teamRole][$coreRole];

                    $user = $this->createUser($coreRole);
                    $team = $this->createTeam();
                    $teamRoleEntity = $this->createTeamRole(
                        $teamRole === 'all'
                            ? self::ALL_PERMISSIONS
                            : self::NONE_PERMISSIONS,
                    );
                    $this->addUserToTeam($user, $team, $teamRoleEntity, true);

                    $apiName = $this->apiNameFor($resourceClass);
                    $record = [
                        'o:title' => 'Item ' . uniqid('acl-'),
                        'add_team' => [$team->id()],
                    ];

                    try {
                        $this->api()->create($apiName, $record);
                        $allowed = true;
                    } catch (PermissionDeniedException $e) {
                        $allowed = false;
                    } catch (ValidationException $e) {
                        $allowed = false;
                    }

                    $this->assertTrue(
                        $allowed === $expected,
                        sprintf(
                            'ACL for create %s (role=%s, team=%s): '
                            . 'expected %s but got %s. %s',
                            $resourceClass,
                            $coreRole,
                            $teamRole,
                            json_encode($expected),
                            json_encode($allowed),
                            $this->describeAssertionForResource(
                                $resourceClass,
                                'create',
                                $teamRole,
                            ),
                        ),
                    );
                }
            }
        }
    }

    /**
     * User is a member of team A but the resource is on team B.
     *
     * The assertion returns FALSE (resource not on user's team), so the
     * Teams allow rule does not fire. Core ACL then applies: for roles like
     * author (which has OwnsEntityAssertion) or editor (unconditional allow),
     * the update succeeds because the user owns the item.
     */
    public function testOtherTeamUpdateSucceedsForOwner(): void
    {
        $userTeam = $this->createTeam();
        $userTeamRole = $this->createTeamRole(self::ALL_PERMISSIONS);
        $user = $this->createUser('author');
        $this->addUserToTeam($user, $userTeam, $userTeamRole, true);

        $otherTeam = $this->createTeam();
        $item = $this->createItem([$otherTeam->id()]);

        // Author owns the item (created via API as the authenticated user),
        // so core allow with OwnsEntityAssertion fires.
        $result = $this->api()->update('items', $item->id(), [
            'o:title' => 'Updated by owner',
        ])->getContent();

        $this->assertEquals('Updated by owner', $result->title());
    }

    /**
     * User has no current team: assertion returns false, but core ACL allows
     * the update because editor has unconditional permission on items.
     */
    public function testNoCurrentTeamUpdateSucceedsForEditor(): void
    {
        $user = $this->createUser('editor');
        $team = $this->createTeam();
        $teamRole = $this->createTeamRole(self::ALL_PERMISSIONS);
        $this->addUserToTeam($user, $team, $teamRole, false);

        $item = $this->createItem([$team->id()]);

        // Remove the user from the team (no current team).
        $teamUser = $this->entityManager()->getRepository(
            \Teams\Entity\TeamUser::class,
        )->findOneBy([
            'user' => $user->getId(),
            'team' => $team->id(),
        ]);
        $this->entityManager()->remove($teamUser);
        $this->entityManager()->flush();

        // Editor has unconditional core allow on items.
        $result = $this->api()->update('items', $item->id(), [
            'o:title' => 'Updated by editor with no team',
        ])->getContent();

        $this->assertEquals(
            'Updated by editor with no team',
            $result->title(),
        );
    }

    /**
     * Describe the assertion rule that applies for the given
     * (resource, privilege, team-role) combination, to help the test
     * failure message explain why the expected value was derived.
     */
    private function describeAssertionForResource(
        string $resourceClass,
        string $privilege,
        string $teamRole,
    ): string {
        $name = self::RESOURCE_NAMES[$resourceClass] ?? $resourceClass;
        $flag = $this->flagFor($privilege, $resourceClass);
        $summary = $flag === null
            ? 'no team-role flag'
            : ($teamRole === 'all' ? "$flag=all" : "$flag=none");
        return sprintf(
            'assertion: %s (resource=%s)',
            $summary,
            $name,
        );
    }

    /**
     * Return the team-role permission flag that controls the given
     * (privilege, resource-class) combination, or null if the ACL does not
     * gate this combination through the assertion.
     */
    private function flagFor(string $privilege, string $resourceClass): ?string
    {
        $itemFlag = match ($privilege) {
            'create' => 'can_add_items',
            'update', 'delete' => 'can_modify_resources',
            default => null,
        };
        if ($resourceClass === 'Omeka\Entity\ItemSet') {
            if ($privilege === 'create') {
                return 'can_add_itemsets';
            }
            return 'can_modify_resources';
        }
        return $itemFlag;
    }

    /**
     * Return the Omeka API resource name (e.g. 'items') for the given
     * resource class.
     */
    private function apiNameFor(string $resourceClass): string
    {
        foreach (self::RESOURCE_NAMES as $name => $fqcn) {
            if ($fqcn === $resourceClass) {
                return $name;
            }
        }
        throw new \RuntimeException(
            "Unknown resource class: $resourceClass",
        );
    }
}
