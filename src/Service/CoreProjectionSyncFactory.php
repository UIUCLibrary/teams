<?php
namespace Teams\Service;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

class CoreProjectionSyncFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        return new CoreProjectionSync(
            $services->get('Omeka\Connection'),
            $services->get('Omeka\EntityManager'),
            $services->get('Omeka\Settings\User'),
            $services->get('Omeka\Logger')
        );
    }
}
