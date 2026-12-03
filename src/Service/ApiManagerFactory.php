<?php
namespace Teams\Service;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Teams\Api\Manager;

/**
 * Builds Teams' transactional API manager in place of Omeka's.
 */
class ApiManagerFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        return new Manager(
            $services->get('Omeka\ApiAdapterManager'),
            $services->get('Omeka\Acl'),
            $services->get('Omeka\Logger'),
            $services->get('MvcTranslator'),
            $services->get(CoreProjectionSync::class),
            $services->get('Omeka\Connection')
        );
    }
}
