<?php
namespace Teams\Service;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

/**
 * Builds the team permission checker.
 *
 * The connection, not the entity manager: the checker reads team_user and
 * team_role rows with plain SELECTs, keeping it off the entity-manager
 * allow-list (bin/arch).
 */
class TeamPermissionCheckerFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        return new TeamPermissionChecker(
            $services->get('Omeka\Connection')
        );
    }
}
