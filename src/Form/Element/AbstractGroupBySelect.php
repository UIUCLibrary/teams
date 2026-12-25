<?php

namespace Teams\Form\Element;

use Laminas\Form\Element\Select;
use Omeka\Api\Manager as ApiManager;
use Omeka\Service\Exception\InvalidArgumentException;

abstract class AbstractGroupBySelect extends Select
{
    /**
     * @var ApiManager
     */
    protected $apiManager;

    /**
     * @param ApiManager $apiManager
     */
    public function setApiManager(ApiManager $apiManager)
    {
        $this->apiManager = $apiManager;
    }

    /**
     * @return ApiManager
     */
    public function getApiManager()
    {
        return $this->apiManager;
    }

    /**
     * Get the resource name.
     *
     * @return string
     */
    abstract public function getResourceName();

    /**
     * Get the team resource name.
     *
     * @return string
     */
    abstract public function getTeamResourceName();

    /**
     * Get the foreign key used for the team entity.
     *
     * @return string
     */
    abstract public function getFK();

    /**
     * Get the value label from a resource.
     *
     * @param $resource
     * @return string
     */
    abstract public function getValueLabel($resource);

    public function getValueOptions(): array
    {
        $query = $this->getOption('query');
        if (!is_array($query)) {
            $query = [];
        }

        $resourceReps = $this->getApiManager()->search($this->getResourceName(), $query)->getContent();

        // Provide a way to filter the resource representations prior to
        // building the value options.
        $callback = $this->getOption('filter_resource_representations');
        if (is_callable($callback)) {
            $resourceReps = $callback($resourceReps);
        }

        $valueOptions = [];
        if ($this->getOption('disable_group_by')) {
            // Group alphabetically by resource label without grouping by owner.
            $resources = [];
            foreach ($resourceReps as $resource) {
                $resources[$this->getValueLabel($resource)][] = $resource->id();
            }
            ksort($resources);
            foreach ($resources as $label => $ids) {
                foreach ($ids as $id) {
                    $valueOptions[$id] = $label;
                }
            }
        } elseif (is_array($this->getOption('group_by')) && array_key_exists('team', $this->getOption('group_by'))) {
            // Group in team or out of team
            $teamId = $this->getOption('group_by')['team'];
            $team = $this->apiManager->search('team', ['id' => $teamId])->getContent()[0] ?? null;
            if (!$team) {
                throw new InvalidArgumentException(
                    'Invalid team id.',
                );
            }
            $inTeamKey = "In team {$team->name()}";
            $notInTeamKey = "Not in team {$team->name()}";
            $groups = [
                $inTeamKey => ['label' => sprintf('In team %s', $team->name()), 'resources' => []],
                $notInTeamKey => ['label' => 'Not in team', 'resources' => []],
                'Added to team' => ['label' => sprintf('Added to team %s', $team->name()), 'resources' => []],
                'Removed from team' => ['label' => sprintf('Removed from team %s', $team->name()), 'resources' => []],
            ];
            $teamResourceIds = $this->apiManager->search(
                $this->getTeamResourceName(),
                ['team' => $team->id()],
                ['returnScalar' => $this->getFK()]
            )->getContent();
            foreach ($resourceReps as $resource) {
                if (in_array($resource->id(), $teamResourceIds)) {
                    $groups[$inTeamKey]['resources'][] = $resource;
                } else {
                    $groups[$notInTeamKey]['resources'][] = $resource;
                }
            }
            ksort($groups);

            foreach ($groups as $group) {
                $options = [];
                foreach ($group['resources'] as $resource) {
                    $options[$resource->id()] = $this->getValueLabel($resource);
                }
                $valueOptions[] = ['label' => $group['label'], 'options' => $options];
            }
        }

        $prependValueOptions = $this->getOption('prepend_value_options');
        if (is_array($prependValueOptions)) {
            $valueOptions = $prependValueOptions + $valueOptions;
        }
        return $valueOptions;
    }
}
