<?php
namespace TeamsTest\Db;

use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Entity\User;
use Teams\Api\Representation\TeamRepresentation;
use Teams\Entity\TeamUser;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Pins the current behaviour of item search visibility filtered by team.
 *
 * Each test builds items across teams (and one with no team), makes an
 * editor a current member of one team, and asserts the exact set of item
 * ids the items API search returns for them.
 */
class VisibilityItemsTest extends DbTestCase
{
    /**
     * Creates two teams and four items: one only in each team, one in both,
     * and one in no team.
     *
     * @return array{TeamRepresentation, TeamRepresentation, int, int, int, int}
     *     Team A, team B, item A only, item B only, item in both, item in no team.
     */
    private function createItemsAcrossTeams(): array
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        return [
            $teamA,
            $teamB,
            $this->createItem([$teamA->id()])->id(),
            $this->createItem([$teamB->id()])->id(),
            $this->createItem([$teamA->id(), $teamB->id()])->id(),
            $this->createItem([])->id(),
        ];
    }

    /**
     * Adds a user to a team as a current member with every team permission.
     *
     * @param User $user
     * @param TeamRepresentation $team The user's current team.
     */
    private function joinCurrentTeam(User $user, TeamRepresentation $team): void
    {
        $this->addUserToTeam($user, $team, $this->createTeamRole(TeamRolePermissions::ALL), true);
    }

    /**
     * Searches items as the given user and returns the ids found, sorted.
     *
     * @param User $user Becomes the authenticated identity for the search.
     * @param array $query Search params.
     * @return int[]
     */
    private function searchItemIdsAs(User $user, array $query = []): array
    {
        $this->login($user);
        $this->clearEntityManager();

        $ids = array_map(
            static fn (ItemRepresentation $item): int => $item->id(),
            $this->api()->search('items', $query)->getContent()
        );
        sort($ids);
        return $ids;
    }

    /**
     * Makes $team the user's current team, clearing any other current one.
     *
     * Mirrors UpdateController::currentTeamAction(): the old membership is
     * cleared before the new one is marked current.
     *
     * @param User $user
     * @param TeamRepresentation $team
     */
    private function switchCurrentTeam(User $user, TeamRepresentation $team): void
    {
        $entityManager = $this->entityManager();
        $repository = $entityManager->getRepository(TeamUser::class);
        $old = $repository->findOneBy(['user' => $user->getId(), 'is_current' => 1]);
        if ($old) {
            $old->setCurrent(null);
            $entityManager->flush();
        }
        $new = $repository->findOneBy(['user' => $user->getId(), 'team' => $team->id()]);
        $new->setCurrent(true);
        $entityManager->flush();
        $this->applyProjection();
    }

    public function testEditorSearchReturnsOnlyItemsOfCurrentTeam(): void
    {
        [$teamA, $teamB, $itemA, $itemB, $itemBoth, $itemNone]
            = $this->createItemsAcrossTeams();
        $user = $this->createUser('editor');
        $this->joinCurrentTeam($user, $teamA);

        $ids = $this->searchItemIdsAs($user);

        $this->assertSame([$itemA, $itemBoth], $ids);
        $this->assertNotContains($itemB, $ids);
        $this->assertNotContains($itemNone, $ids);
    }

    public function testItemInTwoTeamsIsVisibleToMembersOfEitherTeam(): void
    {
        [$teamA, $teamB, $itemA, $itemB, $itemBoth]
            = $this->createItemsAcrossTeams();
        $userOfA = $this->createUser('editor');
        $this->joinCurrentTeam($userOfA, $teamA);
        $userOfB = $this->createUser('editor');
        $this->joinCurrentTeam($userOfB, $teamB);

        $idsForA = $this->searchItemIdsAs($userOfA);
        $idsForB = $this->searchItemIdsAs($userOfB);

        $this->assertSame([$itemA, $itemBoth], $idsForA);
        $this->assertSame([$itemB, $itemBoth], $idsForB);
        $this->assertContains($itemBoth, $idsForA);
        $this->assertContains($itemBoth, $idsForB);
    }

    public function testChangingCurrentTeamChangesWhichItemsSearchReturns(): void
    {
        [$teamA, $teamB, $itemA, $itemB, $itemBoth]
            = $this->createItemsAcrossTeams();
        $user = $this->createUser('editor');
        $this->joinCurrentTeam($user, $teamA);
        $this->addUserToTeam($user, $teamB, $this->createTeamRole(TeamRolePermissions::ALL));

        $before = $this->searchItemIdsAs($user);
        $this->switchCurrentTeam($user, $teamB);
        $after = $this->searchItemIdsAs($user);

        $this->assertSame([$itemA, $itemBoth], $before);
        $this->assertSame([$itemB, $itemBoth], $after);
    }

    /**
     * Known bug: searching items as a user who has team memberships but none
     * marked current writes is_current to the team_user table, because
     * Module::currentTeam() marks the first membership current during the
     * read. The item still becomes visible.
     */
    public function testKnownBugSearchMarksFirstMembershipCurrent(): void
    {
        $team = $this->createTeam();
        $item = $this->createItem([$team->id()]);
        $user = $this->createUser('editor');
        $this->addUserToTeam($user, $team, $this->createTeamRole(TeamRolePermissions::ALL));
        $this->login($user);
        $this->clearEntityManager();

        $currentBefore = (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team_user WHERE user_id = ? AND is_current = 1',
            [$user->getId()]
        );

        $ids = $this->searchItemIdsAs($user);

        // The read itself marked the membership current, leaving an
        // unprojected change for the request's finish event to apply.
        $this->applyProjection();
        $currentAfter = (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team_user WHERE user_id = ? AND is_current = 1',
            [$user->getId()]
        );

        $this->assertSame(0, $currentBefore);
        $this->assertSame(1, $currentAfter);
        $this->assertSame([$item->id()], $ids);
    }
}
