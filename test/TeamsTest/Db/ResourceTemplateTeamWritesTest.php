<?php

namespace TeamsTest\Db;

use Omeka\Api\Exception\ValidationException;
use TeamsTest\DbTestCase;

/**
 * Writes to team_resource_template driven by resource template creation.
 *
 * Module::resourceTemplateCreate() listens on api.hydrate.post of Omeka's
 * ResourceTemplateAdapter. When the request carries o-module-teams:Team it
 * persists one row per listed team without flushing, so entity validation
 * still aborts a duplicate label before anything is written (#146). Without
 * that key (the import path) it looks up the user's current team and flushes
 * immediately.
 */
class ResourceTemplateTeamWritesTest extends DbTestCase
{
    public function testCreatingTemplateWithTwoTeamsAssignsBoth(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();

        $template = $this->api()->create('resource_templates', [
            'o:label' => $this->uniqueName('template'),
            'o-module-teams:Team' => [$teamA->id(), $teamB->id()],
        ])->getContent();

        $this->assertSame(
            [$teamA->id(), $teamB->id()],
            $this->teamIdsForTemplate($template->id())
        );
    }

    /**
     * The import path: with no o-module-teams:Team key the template goes to
     * the user's current team.
     */
    public function testCreatingTemplateWithoutTeamKeyAssignsCurrentTeam(): void
    {
        $team = $this->createTeam();
        $this->addUserToTeam($this->currentUser(), $team, $this->createTeamRole(), true);

        $template = $this->api()->create('resource_templates', [
            'o:label' => $this->uniqueName('template'),
        ])->getContent();

        $this->assertSame([$team->id()], $this->teamIdsForTemplate($template->id()));
    }

    /**
     * Known bug: the import path builds TeamResourceTemplate with the looked-up
     * team, and a user without any team membership gets null, so the entity's
     * constructor rejects the create before validation runs.
     */
    public function testKnownBugCreatingTemplateWithoutTeamKeyAndNoCurrentTeamThrowsTypeError(): void
    {
        $label = $this->uniqueName('template');
        $thrown = null;
        try {
            $this->api()->create('resource_templates', ['o:label' => $label]);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(\TypeError::class, $thrown);
        $this->assertStringContainsString('must be of type Teams\Entity\Team', $thrown->getMessage());
        $this->assertSame(0, $this->countTemplatesByLabel($label));
        $this->assertSame(0, $this->countTeamRowsByLabel($label));
    }

    public function testCreatingTemplateWithDuplicateLabelAndTeamsFailsWithoutTeamRows(): void
    {
        $teamA = $this->createTeam();
        $teamB = $this->createTeam();
        $label = $this->uniqueName('template');
        $this->api()->create('resource_templates', [
            'o:label' => $label,
            'o-module-teams:Team' => [$teamA->id()],
        ]);

        $thrown = null;
        try {
            $this->api()->create('resource_templates', [
                'o:label' => $label,
                'o-module-teams:Team' => [$teamA->id(), $teamB->id()],
            ]);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(ValidationException::class, $thrown);
        $this->assertSame(1, $this->countTemplatesByLabel($label));
        // The listener persists without flushing, so the failed create leaves
        // only the first template's row behind.
        $this->assertSame(1, $this->countTeamRowsByLabel($label));
    }

    /**
     * Returns the team ids linked to a template, ascending.
     *
     * @return int[]
     */
    private function teamIdsForTemplate(int $templateId): array
    {
        return array_map(
            'intval',
            $this->connection()->fetchFirstColumn(
                'SELECT team_id FROM team_resource_template WHERE resource_template_id = ? ORDER BY team_id',
                [$templateId]
            )
        );
    }

    private function countTemplatesByLabel(string $label): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM resource_template WHERE label = ?',
            [$label]
        );
    }

    private function countTeamRowsByLabel(string $label): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team_resource_template trt'
                . ' JOIN resource_template rt ON trt.resource_template_id = rt.id'
                . ' WHERE rt.label = ?',
            [$label]
        );
    }
}
