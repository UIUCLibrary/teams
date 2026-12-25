<?php
namespace TeamsTest\Unit\Form;

use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\ResourceTemplateRepresentation;
use Omeka\Api\Response;
use Omeka\Test\TestCase;
use Teams\Form\Element\ResourceTemplateTeamsSelect;

class GroupBySelectTest extends TestCase
{
    private function template(int $id, string $label): ResourceTemplateRepresentation
    {
        $template = $this->createMock(ResourceTemplateRepresentation::class);
        $template->method('id')->willReturn($id);
        $template->method('label')->willReturn($label);
        return $template;
    }

    private function team(int $id, string $name): object
    {
        return new class($id, $name) {
            public function __construct(private int $id, private string $name)
            {
            }
            public function id(): int
            {
                return $this->id;
            }
            public function name(): string
            {
                return $this->name;
            }
        };
    }

    private function select(array $options, array $templates, array $teamResources, ?object $team = null): ResourceTemplateTeamsSelect
    {
        $api = $this->createMock(ApiManager::class);
        $api->method('search')->willReturnCallback(function (string $resource, array $query = [], array $searchOptions = []) use ($templates, $teamResources, $team) {
            if ($resource === 'resource_templates') {
                return new Response($templates);
            }
            if ($resource === 'team-resource-template') {
                return new Response($teamResources);
            }
            if ($resource === 'team') {
                return new Response($team ? [$team] : []);
            }
            $this->fail("Unexpected API search for {$resource}");
        });

        $select = new ResourceTemplateTeamsSelect('resource_templates', $options);
        $select->setApiManager($api);
        return $select;
    }

    public function testDisableGroupBySortsAlphabeticallyAndPrependsOptions(): void
    {
        $select = $this->select([
            'disable_group_by' => true,
            'prepend_value_options' => [0 => 'None'],
        ], [$this->template(2, 'Zeta'), $this->template(1, 'Alpha')], []);

        $this->assertSame([0 => 'None', 1 => 'Alpha', 2 => 'Zeta'], $select->getValueOptions());
    }

    public function testTeamGroupingShowsAllCurrentGroupsInCurrentOrder(): void
    {
        $select = $this->select([
            'group_by' => ['team' => 7],
            'prepend_value_options' => [0 => 'None'],
        ], [$this->template(10, 'Template A'), $this->template(11, 'Template B')], [10], $this->team(7, 'Catalog'));

        $this->assertSame([
            0 => 'None',
            ['label' => 'In team Catalog', 'options' => [10 => 'Template A']],
            ['label' => 'Not in team', 'options' => [11 => 'Template B']],
            ['label' => 'Removed from team Catalog', 'options' => []],
        ], $select->getValueOptions());
    }

    public function testTeamGroupingWithNoResourcesStillBuildsGroups(): void
    {
        $select = $this->select([
            'group_by' => ['team' => 7],
        ], [], [], $this->team(7, 'Catalog'));

        $this->assertSame([
            ['label' => 'Added to team Catalog', 'options' => []],
            ['label' => 'In team Catalog', 'options' => []],
            ['label' => 'Not in team', 'options' => []],
            ['label' => 'Removed from team Catalog', 'options' => []],
        ], $select->getValueOptions());
    }

    public function testMissingGroupByConfigurationReturnsEmptyOptions(): void
    {
        $select = $this->select([], [$this->template(10, 'Template A')], []);

        $this->assertSame([], $select->getValueOptions());
    }

    public function testTeamGroupingFiltersResourcesThroughCallback(): void
    {
        $select = $this->select([
            'group_by' => ['team' => 7],
            'filter_resource_representations' => static fn (array $resources): array => array_slice($resources, 1),
        ], [$this->template(10, 'Template A'), $this->template(11, 'Template B')], [11], $this->team(7, 'Catalog'));

        $this->assertSame([
            ['label' => 'Added to team Catalog', 'options' => []],
            ['label' => 'In team Catalog', 'options' => [11 => 'Template B']],
            ['label' => 'Not in team', 'options' => []],
            ['label' => 'Removed from team Catalog', 'options' => []],
        ], $select->getValueOptions());
    }
}
