<?php
namespace Teams\Service;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

/**
 * Builds the request-scoped team context.
 *
 * The connection, not the entity manager: TeamContext reads team-user and
 * team-site rows with plain SELECTs, keeping it off the entity-manager
 * allow-list (bin/arch).
 */
class TeamContextFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        return new TeamContext(
            $services->get('Omeka\AuthenticationService'),
            $services->get('Omeka\ApiManager'),
            $services->get('Omeka\Status'),
            $services->get('Omeka\Connection')
        );
    }
}
