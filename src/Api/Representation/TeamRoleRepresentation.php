<?php
namespace Teams\Api\Representation;

use Omeka\Api\Representation\AbstractEntityRepresentation;

//legacy from deciding how much of the module to expose to the API
/**
 * TeamRole representation.
 */
class TeamRoleRepresentation extends AbstractEntityRepresentation
{
    public function getControllerName()
    {
        return 'team-role';
    }

    public function getJsonLdType()
    {
        return 'o-module-teams:team-role';
    }

    public function getJsonLd()
    {
        return [
            'id' => $this->id(),
            'name' => $this->name(),
            'comment' => $this->getComment(),
            'can_administer_team' => $this->canAdministerTeam(),
            'can_add_items' => $this->canAddItems(),
            'can_add_itemsets' => $this->canAddItemsets(),
            'can_modify_resources' => $this->canModifyResources(),
            'can_delete_resources' => $this->canDeleteResources(),
            'can_administer_sites' => $this->canAdministerSites(),
        ];
    }

    public function getReference()
    {
        return new TeamRoleRepresentation($this->resource, $this->getAdapter());
    }
    public function getEntity(): \Omeka\Api\ResourceInterface
    {
        return $this->resource;
    }

    public function name()
    {
        return $this->resource->getName();
    }

    public function getComment()
    {
        return $this->resource->getComment();
    }

    public function canAdministerTeam()
    {

        return $this->resource->getCanAdministerTeam();
    }

    public function canAddItems()
    {

        return $this->resource->getCanAddItems();
    }

    public function canAddItemsets()
    {

        return $this->resource->getCanAddItemsets();
    }

    public function canModifyResources()
    {

        return $this->resource->getCanModifyResources();
    }

    public function canDeleteResources()
    {

        return $this->resource->getCanDeleteResources();
    }

    public function canAdministerSites()
    {

        return $this->resource->getCanAdministerSites();
    }

    public function resources()
    {
        $this->resource->getResources();
    }

    public function id()
    {
        return $this->resource->getId();
    }

}
