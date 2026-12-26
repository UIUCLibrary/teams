<?php

namespace Teams\Service\ViewHelper;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Teams\Service\TeamPermissionChecker;
use Teams\View\Helper\TeamPermission;

/**
 * Builds the teamPermission() view helper over the merged permission
 * checker. The helper holds no rules; it only delegates.
 */
class TeamPermissionFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        return new TeamPermission($services->get(TeamPermissionChecker::class));
    }
}
