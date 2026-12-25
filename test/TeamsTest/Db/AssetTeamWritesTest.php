<?php
namespace TeamsTest\Db;

use Omeka\Entity\Asset;
use TeamsTest\DbTestCase;

/**
 * Team associations saved through the asset API.
 *
 * Module::assetCreate() associates a new asset with the creator's current
 * team, and Module::assetUpdate() diffs the submitted o-module-teams:Team
 * list against the existing team_asset rows, adding and removing the rows
 * that changed.
 *
 * The assetCreate() tests are incomplete: exercising that path requires a
 * real multipart HTTP upload, because Omeka's FileInput validator rejects
 * any tempnam() file (is_uploaded_file() is false for it), so no test can
 * drive the API upload in-process.
 */
class AssetTeamWritesTest extends DbTestCase
{
    public function testCreateAssignsCreatorsCurrentTeam(): void
    {
        $this->markTestIncomplete(
            'assetCreate() is exercised only through a real multipart HTTP ' .
            'upload; Omeka’s FileInput validator rejects tempnam() files, so ' .
            'the upload flow cannot be driven from an in-process test.'
        );
    }

    public function testCreateWithoutCurrentTeamAssociatesNoTeam(): void
    {
        $this->markTestIncomplete(
            'assetCreate() is exercised only through a real multipart HTTP ' .
            'upload; Omeka’s FileInput validator rejects tempnam() files, so ' .
            'the upload flow cannot be driven from an in-process test.'
        );
    }

    public function testUpdateSetsExactlyTheSubmittedTeams(): void
    {
        $asset = $this->createAsset();
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $teamC = $this->createTeam();
        $this->addAssetToTeams($asset->getId(), [$teamA->id(), $teamC->id()]);

        $this->updateAssetWithTeams($asset, [$teamA->id(), $teamB->id()]);

        $this->assertSame(1, $this->countTeamAssets($asset->getId(), $teamA->id()));
        $this->assertSame(1, $this->countTeamAssets($asset->getId(), $teamB->id()));
        $this->assertSame(0, $this->countTeamAssets($asset->getId(), $teamC->id()));
    }

    public function testUpdateWithNullTeamsRemovesAll(): void
    {
        $asset = $this->createAsset();
        $team = $this->createTeam();
        $this->addAssetToTeams($asset->getId(), [$team->id()]);

        $this->updateAssetWithTeams($asset, null);

        $this->assertSame(0, $this->countTeamAssets($asset->getId()));
    }

    public function testUpdateWithoutTeamKeyLeavesTeamsUnchanged(): void
    {
        $asset = $this->createAsset();
        $team = $this->createTeam();
        $this->addAssetToTeams($asset->getId(), [$team->id()]);

        $this->updateAssetWithTeams($asset, null, false);

        $this->assertSame(1, $this->countTeamAssets($asset->getId(), $team->id()));
    }

    /**
     * Submits an asset update through the API.
     *
     * @param bool $includeTeamKey Whether to send o-module-teams:Team at all.
     */
    private function updateAssetWithTeams(Asset $asset, ?array $teamIds, bool $includeTeamKey = true): void
    {
        $data = [
            'o:name' => $asset->getName(),
            'o:alt_text' => 'updated',
        ];
        if ($includeTeamKey) {
            $data['o-module-teams:Team'] = $teamIds;
        }
        $this->api()->update('assets', $asset->getId(), $data);
        $this->clearEntityManager();
    }
}
