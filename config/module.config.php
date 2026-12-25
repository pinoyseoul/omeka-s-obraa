<?php
declare(strict_types=1);

namespace Obraa;

use Laminas\ServiceManager\Factory\InvokableFactory;
use Obraa\Form\ConfigForm;
use Obraa\Service\ItemSyncService;
use Obraa\Service\ItemSyncServiceFactory;
use Obraa\Service\ObraaClient;
use Obraa\Service\ObraaClientFactory;

return [
    'translator' => [
        'translation_file_patterns' => [
            [
                'type' => 'gettext',
                'base_dir' => dirname(__DIR__) . '/language',
                'pattern' => '%s.mo',
                'text_domain' => null,
            ],
        ],
    ],
    'service_manager' => [
        'factories' => [
            ObraaClient::class => ObraaClientFactory::class,
            ItemSyncService::class => ItemSyncServiceFactory::class,
        ],
    ],
    'form_elements' => [
        'factories' => [
            ConfigForm::class => InvokableFactory::class,
        ],
    ],
];
