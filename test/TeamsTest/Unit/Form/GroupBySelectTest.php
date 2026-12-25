<?php

namespace TeamsTest\Unit\Form;

use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\ResourceTemplateRepresentation;
use Omeka\Api\Response;
use Omeka\Service\Exception\InvalidArgumentException;
use Omeka\Test\TestCase;
use Teams\Api\Representation\TeamRepresentation;
use Teams\Form\Element\ResourceTemplateTeamsSelect;

/**
 * Characterise the value options produced by the group-by form elements.
 *
 * Most tests pin the current output. Tests named *Crash* document code paths
 * that currently raise PHP warnings or TypeError; they exist so the fixes
 * keep the intended behaviour.
 */
class GroupBySelectTest extends TestCase
{
    /**
     * Build a ResourceTemplateTeamsSelect whose API returns canned content
     * for each resource name.
     *
     * @param array $elementOptions options for the form element
     * @param array<string, mixed> $content search content keyed by resource
     * @return ResourceTemplateTeamsSelect
     */
    private function select(array $elementOptions, array $content = []): ResourceTemplateTeamsSelect
    {
        $apiManager = $this->createMock(ApiManager::class);
        $apiManager->method('search')
            ->willReturnCallback(function ($resource) use ($content) {
                return new Response($content[$resource] ?? []);
            });

        $select = new ResourceTemplateTeamsSelect();
        $select->setOptions($elementOptions);
        $select->setApiManager($apiManager);
        return $select;
    }

    /**
     * Build a resource template representation mock.
     *
     * @param int $id
     * @param string $label
     * @return ResourceTemplateRepresentation
     */
    private function representation(int $id, string $label): ResourceTemplateRepresentation
    {
        $rep = $this->createMock(ResourceTemplateRepresentation::class);
        $rep->method('id')->willReturn($id);
        $rep->method('label')->willReturn($label);
        return $rep;
    }

    /**
     * Build a team representation mock.
     *
     * @param int $id
     * @param string $name
     * @return TeamRepresentation
     */
    private function team(int $id, string $name): TeamRepresentation
    {
        $team = $this->createMock(TeamRepresentation::class);
        $team->method('id')->willReturn($id);
        $team->method('name')->willReturn($name);
        return $team;
    }

    public function testOwnerGroupByDelegatesToParentValueOptions(): void
    {
        $select = $this->select([
            'group_by' => 'owner',
            'value_options' => ['1' => 'One'],
        ]);

        $this->assertSame(['1' => 'One'], $select->getValueOptions());
    }

    public function testDisableGroupBySortsOptionsByLabel(): void
    {
        $select = $this->select(
            ['disable_group_by' => true],
            ['resource_templates' => [
                $this->representation(2, 'Zeta'),
                $this->representation(1, 'Alpha'),
            ]]
        );

        $this->assertSame([1 => 'Alpha', 2 => 'Zeta'], $select->getValueOptions());
    }

    public function testTeamGroupingPinsGroupLabelsAndOrder(): void
    {
        $select = $this->select(
            ['group_by' => ['team' => 7]],
            [
                'resource_templates' => [
                    $this->representation(1, 'Dublin Core'),
                    $this->representation(2, 'TEI'),
                ],
                'team' => [$this->team(7, 'Digital')],
                'team-resource-template' => [1],
            ]
        );

        $this->assertSame([
            [
                'label' => 'Added to team Digital',
                'options' => [],
            ],
            [
                'label' => 'In team Digital',
                'options' => [1 => 'Dublin Core'],
            ],
            [
                'label' => 'Not in team',
                'options' => [2 => 'TEI'],
            ],
            [
                'label' => 'Removed from team Digital',
                'options' => [],
            ],
        ], $select->getValueOptions());
    }

    public function testTeamBranchAppliesResourceFilterAndPrependedOptions(): void
    {
        $select = $this->select(
            [
                'group_by' => ['team' => 7],
                'filter_resource_representations' => function ($reps) {
                    return array_slice($reps, 0, 1);
                },
                'prepend_value_options' => [['label' => 'None', 'value' => '']],
            ],
            [
                'resource_templates' => [
                    $this->representation(1, 'Dublin Core'),
                    $this->representation(2, 'TEI'),
                ],
                'team' => [$this->team(7, 'Digital')],
                'team-resource-template' => [],
            ]
        );

        // Prepending uses "+" on numeric keys: the prepended entry replaces
        // the first group, and the remaining groups keep their positions.
        $this->assertSame([
            ['label' => 'None', 'value' => ''],
            ['label' => 'In team Digital', 'options' => []],
            ['label' => 'Not in team', 'options' => [1 => 'Dublin Core']],
            ['label' => 'Removed from team Digital', 'options' => []],
        ], $select->getValueOptions());
    }

    /**
     * Crash path: with neither disable_group_by nor a team group_by, no
     * branch assigns $valueOptions, and returning it warns then TypeError.
     */
    public function testNoGroupingCrashReturnsEmptyOptions(): void
    {
        $select = $this->select(
            [],
            ['resource_templates' => [$this->representation(1, 'Dublin Core')]]
        );

        $this->assertSame([], $select->getValueOptions());
    }

    /**
     * Crash path: same as above, but the prepend merge reads $valueOptions
     * first; the prepended options are the evident intended result.
     */
    public function testNoGroupingCrashKeepsPrependedOptions(): void
    {
        $select = $this->select(
            ['prepend_value_options' => [['label' => 'None', 'value' => '']]],
            ['resource_templates' => [$this->representation(1, 'Dublin Core')]]
        );

        $this->assertSame(
            [['label' => 'None', 'value' => '']],
            $select->getValueOptions()
        );
    }

    /**
     * Crash path: an unknown team id warns on the missing offset before the
     * intended InvalidArgumentException is thrown.
     */
    public function testUnknownTeamIdThrowsInvalidTeamId(): void
    {
        $select = $this->select(['group_by' => ['team' => 999]], ['team' => []]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid team id.');
        $select->getValueOptions();
    }
}
