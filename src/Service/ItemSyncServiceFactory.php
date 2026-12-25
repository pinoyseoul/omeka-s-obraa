<?php
declare(strict_types=1);

namespace Obraa\Service;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

class ItemSyncServiceFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null): ItemSyncService
    {
        return new ItemSyncService(
            $services->get(ObraaClient::class),
            $services->get('Omeka\Settings'),
            $services->get('Omeka\ApiManager')
        );
    }
}
