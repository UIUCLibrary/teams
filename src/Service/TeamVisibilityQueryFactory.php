<?php
namespace Teams\Service;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

/**
 * Builds the team visibility query service.
 *
 * Injects the request-scoped team context, settings, status and the database
 * connection, keeping the service off the entity-manager allow-list.
 */
class TeamVisibilityQueryFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        return new TeamVisibilityQuery(
            $services->get(TeamContext::class),
            $services->get('Omeka\Settings'),
            $services->get('Omeka\Status'),
            $services->get('Omeka\Connection')
        );
    }
}
