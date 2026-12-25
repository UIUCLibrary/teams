<?php

namespace TeamsTest\Unit\Form;

use Laminas\Form\Element\Select;
use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Response;
use Omeka\Service\Exception\InvalidArgumentException;
use Omeka\Test\TestCase;
use Teams\Form\Element\ResourceTemplateTeamsSelect;

class GroupBySelectTest extends TestCase
{
    /**
     * Builds a mocked resource template representation with the methods
     * getValueOptions actually calls on resource representations.
     *
     * @param int|string $id
     * @param string $label
     * @return \PHPUnit\Framework\MockObject\MockObject
     */
    private function buildResourceRep(int|string $id, string $label): mixed
    {
        $rep = $this->createMock(\Omeka\Api\Representation\ResourceTemplateRepresentation::class);
        $rep->method('id')->willReturn($id);
        $rep->method('label')->willReturn($label);
        return $rep;
    }

    /**
     * Builds a mocked team representation with the methods getValueOptions
     * actually calls on team representations.
     *
     * @param int|string $id
     * @param string $name
     * @return \PHPUnit\Framework\MockObject\MockObject
     */
    private function buildTeamRep(int|string $id, string $name): mixed
    {
        $team = $this->createMock(\Teams\Api\Representation\TeamRepresentation::class);
        $team->method('id')->willReturn($id);
        $team->method('name')->willReturn($name);
        return $team;
    }

    /**
     * @return \PHPUnit\Framework\MockObject\MockObject&ApiManager
     */
    private function buildApiManager(): ApiManager
    {
        return $this->createMock(ApiManager::class);
    }

    public function testGroupByOwnerDelegatesToParent(): void
    {
        $element = new ResourceTemplateTeamsSelect();
        $element->setOption('group_by', 'owner');

        $mockApiManager = $this->buildApiManager();
        $element->setApiManager($mockApiManager);

        // parent::getValueOptionsValues() populates options from Laminas
        // Select::setValueOptions; call it here so the parent has data to
        // return.
        $element->setValueOptions(['opt1' => 'Option 1', 'opt2' => 'Option 2']);

        $options = $element->getValueOptions();

        $this->assertSame(['opt1' => 'Option 1', 'opt2' => 'Option 2'], $options);
    }

    public function testDisableGroupByReturnsFlatList(): void
    {
        $element = new ResourceTemplateTeamsSelect();
        $element->setOption('disable_group_by', true);
        $element->setOption('query', []);

        $rep1 = $this->buildResourceRep(1, 'Template B');
        $rep2 = $this->buildResourceRep(2, 'Template A');

        $apiManager = $this->buildApiManager();
        $apiManager->method('search')
            ->willReturn(new Response([$rep1, $rep2]));
        $element->setApiManager($apiManager);

        $options = $element->getValueOptions();

        $this->assertCount(2, $options);
        $this->assertContains('Template A', $options);
        $this->assertContains('Template B', $options);
    }

    public function testGroupByTeamGroupsResources(): void
    {
        $element = new ResourceTemplateTeamsSelect();
        $element->setOption('group_by', ['team' => 10]);
        $element->setOption('query', []);

        $team = $this->buildTeamRep(10, 'My Team');
        $repIn = $this->buildResourceRep(1, 'Template In');
        $repOut = $this->buildResourceRep(2, 'Template Out');

        $apiManager = $this->buildApiManager();
        $apiManager->method('search')
            ->willReturnCallback(function (string $resourceName) use ($team, $repIn, $repOut) {
                if ($resourceName === 'team') {
                    return new Response([$team]);
                }
                // team-resource-template search returns the FK column
                if ($resourceName === 'team-resource-template') {
                    return new Response([1]); // id 1 is in the team
                }
                return new Response([$repIn, $repOut]);
            });
        $element->setApiManager($apiManager);

        $options = $element->getValueOptions();

        $this->assertCount(2, $options);
        // ksort puts "In team" before "Not in team"
        $this->assertSame('In team My Team', $options[0]['label']);
        $this->assertSame([1 => 'Template In'], $options[0]['options']);
        $this->assertSame('Not in team', $options[1]['label']);
        $this->assertSame([2 => 'Template Out'], $options[1]['options']);
    }

    public function testGroupByTeamSkipsEmptyGroups(): void
    {
        // When no resources match a group, that group is omitted from the
        // output. This exercises the empty($group['resources']) guard and
        // the removed dead-code branch.
        $element = new ResourceTemplateTeamsSelect();
        $element->setOption('group_by', ['team' => 10]);
        $element->setOption('query', []);

        $team = $this->buildTeamRep(10, 'My Team');
        $repIn = $this->buildResourceRep(1, 'Template In');

        $apiManager = $this->buildApiManager();
        $apiManager->method('search')
            ->willReturnCallback(function (string $resourceName) use ($team, $repIn) {
                if ($resourceName === 'team') {
                    return new Response([$team]);
                }
                if ($resourceName === 'team-resource-template') {
                    return new Response([1]);
                }
                return new Response([$repIn]);
            });
        $element->setApiManager($apiManager);

        $options = $element->getValueOptions();

        $this->assertCount(1, $options);
        $this->assertSame('In team My Team', $options[0]['label']);
    }

    public function testInvalidTeamIdThrows(): void
    {
        $element = new ResourceTemplateTeamsSelect();
        $element->setOption('group_by', ['team' => 999]);
        $element->setOption('query', []);

        $apiManager = $this->buildApiManager();
        $apiManager->method('search')
            ->willReturn(new Response([]));
        $element->setApiManager($apiManager);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid team id.');

        $element->getValueOptions();
    }

    public function testPrependValueOptionsIsPrepended(): void
    {
        $element = new ResourceTemplateTeamsSelect();
        $element->setOption('disable_group_by', true);
        $element->setOption('prepend_value_options', ['0' => '— Any —']);
        $element->setOption('query', []);

        $rep1 = $this->buildResourceRep(1, 'Template A');

        $apiManager = $this->buildApiManager();
        $apiManager->method('search')
            ->willReturn(new Response([$rep1]));
        $element->setApiManager($apiManager);

        $options = $element->getValueOptions();

        $this->assertSame('— Any —', $options[0]);
        $this->assertSame('Template A', $options[1]);
    }

    public function testEmptyResourceListProducesEmptyOptions(): void
    {
        // An empty resource list must not crash.
        $element = new ResourceTemplateTeamsSelect();
        $element->setOption('disable_group_by', true);
        $element->setOption('query', []);

        $apiManager = $this->buildApiManager();
        $apiManager->method('search')
            ->willReturn(new Response([]));
        $element->setApiManager($apiManager);

        $options = $element->getValueOptions();

        $this->assertSame([], $options);
    }
}
