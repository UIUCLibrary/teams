<?php

namespace TeamsTest\Unit\Form;

use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Response;
use Omeka\Api\Representation\ResourceTemplateRepresentation;
use Omeka\Service\Exception\InvalidArgumentException;
use Omeka\Test\TestCase;
use Teams\Api\Representation\TeamRepresentation;
use Teams\Form\Element\ResourceTemplateTeamsSelect;

class GroupBySelectTest extends TestCase
{
    private function makeResource(int $id, string $label): ResourceTemplateRepresentation
    {
        $resource = $this->createMock(ResourceTemplateRepresentation::class);
        $resource->method('id')->willReturn($id);
        $resource->method('label')->willReturn($label);
        return $resource;
    }

    private function makeTeam(int $id, string $name): TeamRepresentation
    {
        $team = $this->createMock(TeamRepresentation::class);
        $team->method('id')->willReturn($id);
        $team->method('name')->willReturn($name);
        return $team;
    }

    private function makeElement(array $options, array $searchContent): ResourceTemplateTeamsSelect
    {
        $element = new ResourceTemplateTeamsSelect();
        $apiManager = $this->createMock(ApiManager::class);
        $apiManager->method('search')->willReturnCallback(function ($resource, $data = [], $options = []) use ($searchContent) {
            if (!array_key_exists($resource, $searchContent)) {
                throw new \RuntimeException("Unexpected search for {$resource}");
            }
            return new Response($searchContent[$resource]);
        });
        $element->setApiManager($apiManager);
        foreach ($options as $key => $value) {
            $element->setOption($key, $value);
        }
        return $element;
    }

    public function testReturnsFlatOptionsSortedByLabelWhenGroupByDisabled(): void
    {
        $alpha = $this->makeResource(10, 'Alpha');
        $beta = $this->makeResource(20, 'Beta');
        $element = $this->makeElement(['disable_group_by' => true], [
            'resource_templates' => [$beta, $alpha],
        ]);

        $this->assertSame(
            [10 => 'Alpha', 20 => 'Beta'],
            $element->getValueOptions()
        );
    }

    public function testGroupsResourcesByTeamMembershipAndSortsGroupsAlphabetically(): void
    {
        $alpha = $this->makeResource(10, 'Alpha');
        $beta = $this->makeResource(20, 'Beta');
        $gamma = $this->makeResource(30, 'Gamma');
        $element = $this->makeElement(['group_by' => ['team' => 5]], [
            'resource_templates' => [$alpha, $beta, $gamma],
            'team' => [$this->makeTeam(5, 'Engineering')],
            'team-resource-template' => [10, 30],
        ]);

        $valueOptions = $element->getValueOptions();

        // ksort orders the groups alphabetically:
        $this->assertSame(
            [
                ['label' => 'Added to team Engineering', 'options' => []],
                ['label' => 'In team Engineering', 'options' => [10 => 'Alpha', 30 => 'Gamma']],
                ['label' => 'Not in team', 'options' => [20 => 'Beta']],
                ['label' => 'Removed from team Engineering', 'options' => []],
            ],
            $valueOptions
        );
    }

    public function testPrependValueOptionsAreAddedFirst(): void
    {
        $alpha = $this->makeResource(10, 'Alpha');
        $element = $this->makeElement([
            'disable_group_by' => true,
            'prepend_value_options' => ['1' => 'Prepended option'],
        ], [
            'resource_templates' => [$alpha],
        ]);

        $valueOptions = $element->getValueOptions();

        $this->assertSame('Prepended option', $valueOptions['1']);
        $this->assertSame('Alpha', $valueOptions['10']);
    }

    public function testAppliesFilterResourceRepresentationsCallback(): void
    {
        $alpha = $this->makeResource(10, 'Alpha');
        $beta = $this->makeResource(20, 'Beta');
        $element = $this->makeElement([
            'disable_group_by' => true,
            'filter_resource_representations' => function ($resources) {
                return array_filter($resources, function ($resource) {
                    return $resource->id() === 10;
                });
            },
        ], [
            'resource_templates' => [$alpha, $beta],
        ]);

        $this->assertSame([10 => 'Alpha'], $element->getValueOptions());
    }

    public function testSkipsMissingTeamWithInvalidArgumentException(): void
    {
        $element = $this->makeElement(['group_by' => ['team' => 99]], [
            'resource_templates' => [],
            'team' => [],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid team id.');
        $element->getValueOptions();
    }

    public function testReturnsEmptyOptionsWhenGroupByIsNotConfigured(): void
    {
        $alpha = $this->makeResource(10, 'Alpha');
        $element = $this->makeElement([], [
            'resource_templates' => [$alpha],
        ]);

        $this->assertSame([], $element->getValueOptions());
    }
}
