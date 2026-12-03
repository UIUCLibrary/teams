<?php
namespace TeamsTest\Db;

use Omeka\Api\Representation\ResourceTemplateRepresentation;
use Teams\Api\Representation\TeamRepresentation;
use TeamsTest\DbTestCase;

/**
 * Team associations saved by the resource template form.
 *
 * Module::resourceTemplateUpdate() diffs the submitted teams against the
 * existing team_resource_template rows and only adds or removes the rows
 * that changed.
 */
class ResourceTemplateTeamsTest extends DbTestCase
{
    public function testCreatingTemplateWithTeamAssociatesIt(): void
    {
        $team = $this->createTeam();

        $template = $this->createResourceTemplate([$team->id()]);

        $this->assertSame(1, $this->countTemplateTeams($template->id(), $team->id()));
    }

    public function testAddingTeamAssociatesIt(): void
    {
        [$teamX, $teamY, $template] = $this->createTemplateWithTeamXAndTeamY();

        $this->assertSame(1, $this->countTemplateTeams($template->id(), $teamY->id()));
    }

    public function testAddingTeamKeepsExistingTeam(): void
    {
        [$teamX, $teamY, $template] = $this->createTemplateWithTeamXAndTeamY();

        $this->assertSame(1, $this->countTemplateTeams($template->id(), $teamX->id()));
    }

    public function testRemovingTeamDissociatesIt(): void
    {
        [$teamX, $teamY, $template] = $this->createTemplateWithTeamXAndTeamY();

        $this->updateTemplateTeams($template, [$teamY->id()]);

        $this->assertSame(0, $this->countTemplateTeams($template->id(), $teamX->id()));
    }

    public function testRemovingTeamKeepsOtherTeam(): void
    {
        [$teamX, $teamY, $template] = $this->createTemplateWithTeamXAndTeamY();

        $this->updateTemplateTeams($template, [$teamY->id()]);

        $this->assertSame(1, $this->countTemplateTeams($template->id(), $teamY->id()));
    }

    /**
     * Creates a template with team X, then adds team Y through the form.
     *
     * @return array{0: TeamRepresentation, 1: TeamRepresentation, 2: ResourceTemplateRepresentation}
     */
    private function createTemplateWithTeamXAndTeamY(): array
    {
        $teamX = $this->createTeam();
        $teamY = $this->createTeam();
        $template = $this->createResourceTemplate([$teamX->id()]);
        $this->updateTemplateTeams($template, [$teamX->id(), $teamY->id()]);
        return [$teamX, $teamY, $template];
    }

    /**
     * @param int[] $teamIds
     * @return ResourceTemplateRepresentation
     */
    private function createResourceTemplate(array $teamIds): ResourceTemplateRepresentation
    {
        return $this->api()->create('resource_templates', [
            'o:label' => $this->uniqueName('template'),
            'o-module-teams:Team' => $teamIds,
        ])->getContent();
    }

    /**
     * @param ResourceTemplateRepresentation $template
     * @param int[] $teamIds
     */
    private function updateTemplateTeams(ResourceTemplateRepresentation $template, array $teamIds): void
    {
        $this->api()->update('resource_templates', $template->id(), [
            'o:label' => $template->label(),
            'o-module-teams:Team' => $teamIds,
        ]);
        $this->clearEntityManager();
    }

    private function countTemplateTeams(int $templateId, int $teamId): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team_resource_template WHERE resource_template_id = ? AND team_id = ?',
            [$templateId, $teamId]
        );
    }
}
