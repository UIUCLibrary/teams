<?php

namespace TeamsTest\Db;

use TeamsTest\DbTestCase;

/**
 * Team rows written by the batch request paths: Module::itemBatchCreate()
 * on ItemAdapter and ItemSetAdapter api.execute.post, and batch update,
 * where Module::processTeamBatchEditData() on api.preprocess_batch_update
 * carries the add_team key into each item subrequest and
 * Module::itemUpdate() resolves it. Also covers the Collecting integration
 * hook Module::collectingItemCreate().
 */
class BatchTeamWritesTest extends DbTestCase
{
    /**
     * Known bug: batch-creating items that carry media assigns no team at
     * all. Each subrequest's itemCreate links the new item and its media to
     * the owner's current team; itemBatchCreate then persists those same
     * team_resource rows a second time, its flush dies on the duplicate
     * primary key, and the whole batch (items and media included) rolls
     * back. A fix that skips already-linked resources would let the batch
     * through and fail this test.
     */
    public function testKnownBugBatchCreateWithMediaRollsBackTheWholeBatch(): void
    {
        $team = $this->createTeam();
        $this->addUserToTeam($this->currentUser(), $team, $this->createTeamRole(), true);

        try {
            $this->api()->batchCreate('items', [
                [
                    'o:title' => 'Batch item one',
                    'o:media' => [['o:ingester' => 'html', 'html' => '<p>one</p>']],
                ],
                [
                    'o:title' => 'Batch item two',
                    'o:media' => [['o:ingester' => 'html', 'html' => '<p>two</p>']],
                ],
            ]);
            $this->fail('Batch create with media was expected to fail when the owner has a current team.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('Duplicate entry', $e->getMessage());
        }

        $this->assertSame(
            0,
            (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM team_resource')
        );
        $this->assertSame(
            0,
            (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM item')
        );
        $this->assertSame(
            0,
            (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM media')
        );
    }

    /**
     * A batch update whose shared data carries add_team links every
     * selected item, and each item's media, to the team: the subrequest for
     * each item runs through itemUpdate, which resolves add_team for the
     * resource and all of its media.
     */
    public function testBatchUpdateAddTeamLinksEachItemAndTheirMedia(): void
    {
        $team = $this->createTeam();
        $plain = $this->api()->create('items', ['o:title' => 'Plain batch item'])->getContent();
        $withMedia = $this->api()->create('items', [
            'o:title' => 'Media batch item',
            'o:media' => [['o:ingester' => 'html', 'html' => '<p>media</p>']],
        ])->getContent();
        $media = $withMedia->media();
        $this->assertCount(1, $media);

        $this->api()->batchUpdate(
            'items',
            [$plain->id(), $withMedia->id()],
            ['add_team' => [$team->id()]]
        );

        $this->assertSame([$team->id() => 1], $this->teamResourceRows($plain->id()));
        $this->assertSame([$team->id() => 1], $this->teamResourceRows($withMedia->id()));
        $this->assertSame([$team->id() => 1], $this->teamResourceRows($media[0]->id()));
    }

    /**
     * collectingItemCreate is attached to the Collecting module's
     * CollectingItemAdapter on api.hydrate.pre: an item collected into a
     * site joins every team that owns one of its sites, through
     * Module::addTeam(). The hook cannot be exercised unless the Collecting
     * module is installed alongside Teams.
     */
    public function testItemCollectedIntoTeamSiteJoinsTheTeams(): void
    {
        if (!class_exists(\Collecting\Api\Adapter\CollectingItemAdapter::class)) {
            $this->markTestSkipped(
                'collectingItemCreate is attached to Collecting\Api\Adapter\CollectingItemAdapter'
                . ' on api.hydrate.pre; the Collecting module is not installed in the test'
                . ' environment, so an item collected into a team site cannot be created here.'
            );
        }

        $this->markTestIncomplete(
            'With Collecting installed, create a collect bound to a team site and assert the'
            . ' new item gains a team_resource row for that team.'
        );
    }
}
