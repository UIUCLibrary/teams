<?php
namespace TeamsTest\Db;

use Omeka\Entity\User;
use Teams\Api\Representation\TeamRepresentation;
use TeamsTest\DbTestCase;
use TeamsTest\TeamRolePermissions;

/**
 * Pins the current behaviour of API search visibility per resource type.
 *
 * Each test builds records of one resource type across teams (and one with
 * no team), makes a user a current member of team A, searches as that user,
 * and asserts the exact set of ids returned, with no team B or teamless
 * record among them.
 */
class VisibilityResourceTypesTest extends DbTestCase
{
    /**
     * Creates team A and team B and four records through $create: one only
     * in A, one only in B, one in both, and one in no team. Then makes a new
     * editor a current member of A and logs them in.
     *
     * @param callable(int[]): int $create Receives team ids, returns the id.
     * @return array{TeamRepresentation, User, int, int, int, int}
     *     Team A, the user whose current team is A, record in A only, record
     *     in B only, record in both, record in no team.
     */
    private function recordsAcrossTeams(callable $create): array
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $recordA = $create([$teamA->id()]);
        $recordB = $create([$teamB->id()]);
        $recordBoth = $create([$teamA->id(), $teamB->id()]);
        $recordNone = $create([]);
        $user = $this->createUser('editor');
        $this->addUserToTeam($user, $teamA, $this->createTeamRole(TeamRolePermissions::ALL), true);
        $this->login($user);
        $this->clearEntityManager();
        return [$teamA, $user, $recordA, $recordB, $recordBoth, $recordNone];
    }

    /**
     * Searches an API resource as the logged-in user and returns sorted ids.
     *
     * @param string $resource
     * @param array $query
     * @return int[]
     */
    private function searchIds(string $resource, array $query = []): array
    {
        $this->clearEntityManager();
        $ids = array_map(
            static fn ($record): int => $record->id(),
            $this->api()->search($resource, $query)->getContent()
        );
        sort($ids);
        return $ids;
    }

    /**
     * Asserts a search returns the records in team A (only or shared) and
     * excludes the team B and teamless records.
     *
     * @param int[] $ids
     * @param int $recordA
     * @param int $recordB
     * @param int $recordBoth
     * @param int $recordNone
     */
    private function assertOnlyTeamARecords(array $ids, int $recordA, int $recordB, int $recordBoth, int $recordNone): void
    {
        $this->assertSame([$recordA, $recordBoth], $ids);
        $this->assertNotContains($recordB, $ids);
        $this->assertNotContains($recordNone, $ids);
    }

    public function testItemSetSearchAsCurrentTeamMemberReturnsOnlyCurrentTeamItemSets(): void
    {
        [, , $setA, $setB, $setBoth, $setNone] = $this->recordsAcrossTeams(
            fn (array $teamIds): int => $this->api()->create('item_sets', [
                'o:is_public' => true,
                'add_team' => $teamIds,
            ])->getContent()->id()
        );

        $ids = $this->searchIds('item_sets');

        $this->assertOnlyTeamARecords($ids, $setA, $setB, $setBoth, $setNone);
    }

    public function testMediaSearchAsCurrentTeamMemberReturnsOnlyCurrentTeamMedia(): void
    {
        [, , $mediaA, $mediaB, $mediaBoth, $mediaNone] = $this->recordsAcrossTeams(
            function (array $teamIds): int {
                $ingester = [
                    'o:ingester' => 'html',
                    'html' => '<p>' . $this->uniqueName('media') . '</p>',
                ];
                return $this->api()->create('items', [
                    'team' => $teamIds,
                    'o:media' => [$ingester],
                ])->getContent()->media()[0]->id();
            }
        );

        $ids = $this->searchIds('media');

        $this->assertOnlyTeamARecords($ids, $mediaA, $mediaB, $mediaBoth, $mediaNone);
    }

    public function testSiteSearchAsCurrentTeamMemberReturnsOnlyCurrentTeamSites(): void
    {
        [, , $siteA, $siteB, $siteBoth, $siteNone] = $this->recordsAcrossTeams(
            fn (array $teamIds): int => $this->createSite($teamIds)->id()
        );

        $ids = $this->searchIds('sites');

        $this->assertOnlyTeamARecords($ids, $siteA, $siteB, $siteBoth, $siteNone);
    }

    public function testResourceTemplateSearchAsCurrentTeamMemberReturnsOnlyCurrentTeamTemplates(): void
    {
        [, , $templateA, $templateB, $templateBoth, $templateNone] = $this->recordsAcrossTeams(
            fn (array $teamIds): int => $this->api()->create('resource_templates', [
                'o:label' => $this->uniqueName('template'),
                'o-module-teams:Team' => $teamIds,
            ])->getContent()->id()
        );

        $ids = $this->searchIds('resource_templates');

        $this->assertOnlyTeamARecords($ids, $templateA, $templateB, $templateBoth, $templateNone);
    }

    public function testAssetSearchAsCurrentTeamMemberReturnsOnlyCurrentTeamAssets(): void
    {
        [, , $assetA, $assetB, $assetBoth, $assetNone] = $this->recordsAcrossTeams(
            function (array $teamIds): int {
                $asset = $this->createAsset();
                $this->addAssetToTeams($asset->getId(), $teamIds);
                return $asset->getId();
            }
        );

        $ids = $this->searchIds('assets');

        $this->assertOnlyTeamARecords($ids, $assetA, $assetB, $assetBoth, $assetNone);
    }

    public function testUserSearchAsCurrentTeamMemberReturnsOnlyUsersOfCurrentTeam(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $role = $this->createTeamRole(TeamRolePermissions::ALL);
        $userA = $this->createUser('editor');
        $userB = $this->createUser('editor');
        $userBoth = $this->createUser('editor');
        $userNone = $this->createUser('editor');
        $searcher = $this->createUser('editor');
        $this->addUserToTeam($userA, $teamA, $role);
        $this->addUserToTeam($userB, $teamB, $role);
        $this->addUserToTeam($userBoth, $teamA, $role);
        $this->addUserToTeam($userBoth, $teamB, $role);
        $this->addUserToTeam($searcher, $teamA, $role, true);
        $this->login($searcher);
        $this->clearEntityManager();

        $ids = $this->searchIds('users');

        $this->assertContains($userA->getId(), $ids);
        $this->assertContains($userBoth->getId(), $ids);
        $this->assertContains($searcher->getId(), $ids);
        $this->assertNotContains($userB->getId(), $ids);
        $this->assertNotContains($userNone->getId(), $ids);
    }

    public function testVocabularySearchAsCurrentTeamMemberIsNotFilteredByTeam(): void
    {
        $vocabularyA = $this->api()->create('vocabularies', [
            'o:namespace_uri' => 'https://example.com/vocab/a/' . $this->uniqueName('ns'),
            'o:prefix' => $this->uniqueName('vocabA'),
            'o:label' => 'Vocabulary A',
        ])->getContent();
        $vocabularyB = $this->api()->create('vocabularies', [
            'o:namespace_uri' => 'https://example.com/vocab/b/' . $this->uniqueName('ns'),
            'o:prefix' => $this->uniqueName('vocabB'),
            'o:label' => 'Vocabulary B',
        ])->getContent();
        $teamA = $this->createTeam();
        $user = $this->createUser('editor');
        $this->addUserToTeam($user, $teamA, $this->createTeamRole(TeamRolePermissions::ALL), true);
        $this->login($user);
        $this->clearEntityManager();

        $ids = $this->searchIds('vocabularies');

        $this->assertContains($vocabularyA->id(), $ids);
        $this->assertContains($vocabularyB->id(), $ids);
    }
}
