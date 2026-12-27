<?php
namespace Teams\Api\Representation;

use Omeka\Api\Representation\AbstractEntityRepresentation;

//legacy from deciding how much of the module to expose to the API
/**
 * TeamUserRepresentation representation.
 */
class TeamUserRepresentation extends AbstractEntityRepresentation
{
    public function getJsonLdType()
    {
        return 'o-module-teams:TeamUser';
    }

    public function getJsonLd()
    {
        return [
            'o:team' => [
                'o:id' => $this->team()->getId(),
                'o:name' => $this->team()->getName(),
            ],
            'o:user' =>
                [
                    'o:id' => $this->user()->getId(),
                    'o:name' => $this->user()->getName(),
                ],
            'o:role' => [
                'o:id' => $this->role()->getId(),
                'o:name' => $this->role()->getName(),
            ],
            'o:current' => $this->current(),

        ];
    }

    public function getReference()
    {
        return new TeamUserReference($this->resource, $this->adapter);
    }
    public function getEntity(): \Omeka\Api\ResourceInterface
    {
        return $this->resource;
    }

    public function team()
    {
        return $this->resource->getTeam();
    }

    public function user()
    {
        return $this->resource->getUser();
    }

    public function role()
    {
        return $this->resource->getRole();
    }

    /**
     * Says whether this membership is its user's current one.
     *
     * The current team is derived: the membership with the greatest
     * current_rank, ties broken by the lowest team_user id.
     *
     * @return bool
     */
    public function current(): bool
    {
        $connection = $this->getAdapter()->getServiceLocator()->get('Omeka\Connection');
        $currentId = $connection->fetchOne(
            'SELECT id FROM team_user WHERE user_id = ? ORDER BY current_rank DESC, id ASC LIMIT 1',
            [$this->user()->getId()]
        );
        return $currentId !== false && (int) $currentId === (int) $this->resource->getId();
    }

    //    public function media()
    //    {
    //        $media = [];
    //        $mediaAdapter = $this->getAdapter('media');
    //        foreach ($this->resource->getMedia() as $mediaEntity) {
    //            $media[] = $mediaAdapter->getRepresentation($mediaEntity);
    //        }
    //        return $media;
    //    }

}
