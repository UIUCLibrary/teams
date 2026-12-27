<?php
namespace Teams\Service;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

/**
 * Builds the team user service.
 *
 * Writes go through the API manager and reads through the connection,
 * keeping the service off the entity-manager allow-list (bin/arch).
 */
class TeamUserServiceFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        return new TeamUserService(
            $services->get('Omeka\ApiManager'),
            $services->get('Omeka\Connection')
        );
    }
}
