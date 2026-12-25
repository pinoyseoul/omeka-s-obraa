<?php
declare(strict_types=1);

namespace Obraa;

use Laminas\EventManager\Event;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\Mvc\Controller\AbstractController;
use Laminas\Mvc\MvcEvent;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Module\AbstractModule;
use Obraa\Form\ConfigForm;
use Obraa\Job\SyncItems;
use Obraa\Service\ItemSyncService;
use Obraa\Service\ObraaClient;

class Module extends AbstractModule
{
    /** @var array<int, string> Captures PID on api.delete.pre before Doctrine removes the item */
    private static array $pendingDeletePids = [];

    public function getConfig()
    {
        return include __DIR__ . '/config/module.config.php';
    }

    public function onBootstrap(MvcEvent $event)
    {
        parent::onBootstrap($event);

        // Attach AI scraping opt-out HTTP headers on public Omeka S item pages before response flush
        $application = $event->getApplication();
        $application->getEventManager()->attach(
            MvcEvent::EVENT_RENDER,
            [$this, 'onMvcRenderAddAiHeaders'],
            -100
        );
    }

    public function getConfigForm(PhpRenderer $renderer)
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        $form = $services->get('FormElementManager')->get(ConfigForm::class);

        $detectedBaseUrl = '';
        try {
            $serverUrl = $services->get('ViewHelperManager')->get('serverUrl');
            $detectedBaseUrl = rtrim((string) $serverUrl(), '/');
        } catch (\Throwable $e) {
            $detectedBaseUrl = '';
        }

        $savedToken = trim((string) $settings->get('obraa_api_token', ''));
        if ($savedToken !== '' && $form->has('obraa_api_token')) {
            $tokenEl = $form->get('obraa_api_token');
            $tokenEl->setAttribute('placeholder', 'Saved: ' . ObraaClient::maskToken($savedToken));
        }

        $form->setData([
            'obraa_api_token' => '',
            'obraa_clear_token' => false,
            'obraa_api_url' => $settings->get('obraa_api_url', ObraaClient::DEFAULT_API_URL),
            'obraa_public_base_url' => $settings->get('obraa_public_base_url', $detectedBaseUrl),
            'obraa_site_slug' => $settings->get('obraa_site_slug', ''),
            'obraa_properties' => $settings->get('obraa_properties', 'dcterms:identifier, bibo:doi, bibo:isbn, bibo:issn'),
            'obraa_auto_sync' => $settings->get('obraa_auto_sync', true),
            'obraa_auto_mint_ark' => $settings->get('obraa_auto_mint_ark', false),
            'obraa_tombstone_on_delete' => $settings->get('obraa_tombstone_on_delete', true),
            'obraa_tdm_reservation' => $settings->get('obraa_tdm_reservation', true),
            'obraa_emit_ai_headers' => $settings->get('obraa_emit_ai_headers', true),
            'obraa_ai_disclosure' => $settings->get('obraa_ai_disclosure', 'none'),
            'obraa_timeout_seconds' => $settings->get('obraa_timeout_seconds', 10),
            'obraa_sync_existing_now' => false,
        ]);

        $form->prepare();

        return $renderer->formCollection($form, false);
    }

    public function handleConfigForm(AbstractController $controller)
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        $form = $services->get('FormElementManager')->get(ConfigForm::class);
        $params = $controller->params()->fromPost();

        $form->setData($params);
        if (!$form->isValid()) {
            $controller->messenger()->addFormErrors($form);
            return false;
        }

        $data = $form->getData();
        $submittedToken = trim((string) ($data['obraa_api_token'] ?? ''));
        $existingToken = trim((string) $settings->get('obraa_api_token', ''));
        $clearToken = !empty($data['obraa_clear_token']);
        // Preserve existing saved token when password field is submitted blank unless explicitly cleared
        if ($clearToken && $submittedToken === '') {
            $effectiveToken = '';
        } else {
            $effectiveToken = $submittedToken !== '' ? $submittedToken : $existingToken;
        }

        $apiUrl = trim((string) ($data['obraa_api_url'] ?? ObraaClient::DEFAULT_API_URL));
        $publicBaseUrl = rtrim(trim((string) ($data['obraa_public_base_url'] ?? '')), '/');

        if ($publicBaseUrl === '') {
            try {
                $serverUrl = $services->get('ViewHelperManager')->get('serverUrl');
                $publicBaseUrl = rtrim((string) $serverUrl(), '/');
            } catch (\Throwable $e) {
                $publicBaseUrl = '';
            }
        }

        $props = trim((string) ($data['obraa_properties'] ?? ''));
        $settings->set('obraa_api_token', $effectiveToken);
        $settings->set('obraa_api_url', $apiUrl !== '' ? $apiUrl : ObraaClient::DEFAULT_API_URL);
        $settings->set('obraa_public_base_url', $publicBaseUrl);
        $settings->set('obraa_site_slug', trim((string) ($data['obraa_site_slug'] ?? '')));
        $settings->set('obraa_properties', $props !== '' ? $props : 'dcterms:identifier, bibo:doi, bibo:isbn, bibo:issn');
        $settings->set('obraa_auto_sync', !empty($data['obraa_auto_sync']));
        $settings->set('obraa_auto_mint_ark', !empty($data['obraa_auto_mint_ark']));
        $settings->set('obraa_tombstone_on_delete', !empty($data['obraa_tombstone_on_delete']));
        $settings->set('obraa_tdm_reservation', !empty($data['obraa_tdm_reservation']));
        $settings->set('obraa_emit_ai_headers', !empty($data['obraa_emit_ai_headers']));
        $settings->set('obraa_ai_disclosure', trim((string) ($data['obraa_ai_disclosure'] ?? 'none')));
        $settings->set('obraa_timeout_seconds', max(2, min(30, (int) ($data['obraa_timeout_seconds'] ?? 10))));

        // Instant token verification feedback via /api/partner/whoami
        if ($effectiveToken !== '') {
            try {
                /** @var ObraaClient $client */
                $client = $services->build(ObraaClient::class);
                $who = $client->whoami();
                if ($who['ok']) {
                    $orgName = (string) ($who['data']['name'] ?? $who['data']['partnerId'] ?? 'OBRAA Partner');
                    $controller->messenger()->addSuccess(sprintf('Connected to OBRAA as %s.', $orgName));
                } else {
                    $controller->messenger()->addWarning(sprintf(
                        'Settings saved, but OBRAA token check failed (%s). Verify your token (%s) at obraa.org/organization.',
                        (string) ($who['error'] ?? 'unknown error'),
                        ObraaClient::maskToken($effectiveToken)
                    ));
                }
            } catch (\Throwable $e) {
                $controller->messenger()->addWarning('Settings saved, but OBRAA connection test could not complete right now.');
            }
        }

        // Optional one-click background backfill for existing public items
        if (!empty($data['obraa_sync_existing_now']) && $effectiveToken !== '') {
            try {
                $dispatcher = $services->get('Omeka\Job\Dispatcher');
                $dispatcher->dispatch(SyncItems::class, ['dry_run' => false]);
                $controller->messenger()->addSuccess('Started background job to sync existing public items with OBRAA.');
            } catch (\Throwable $e) {
                $controller->messenger()->addWarning('Settings saved, but could not dispatch the background sync job.');
            }
        }

        return true;
    }

    public function uninstall(ServiceLocatorInterface $serviceLocator): void
    {
        $settings = $serviceLocator->get('Omeka\Settings');
        foreach ([
            'obraa_api_token',
            'obraa_api_url',
            'obraa_public_base_url',
            'obraa_site_slug',
            'obraa_properties',
            'obraa_auto_sync',
            'obraa_auto_mint_ark',
            'obraa_tombstone_on_delete',
            'obraa_tdm_reservation',
            'obraa_emit_ai_headers',
            'obraa_ai_disclosure',
            'obraa_timeout_seconds',
        ] as $key) {
            $settings->delete($key);
        }
    }

    public function attachListeners(SharedEventManagerInterface $sharedEventManager)
    {
        $sharedEventManager->attach(
            'Omeka\Api\Adapter\ItemAdapter',
            'api.create.post',
            [$this, 'onItemSavePost']
        );
        $sharedEventManager->attach(
            'Omeka\Api\Adapter\ItemAdapter',
            'api.update.post',
            [$this, 'onItemSavePost']
        );
        $sharedEventManager->attach(
            'Omeka\Api\Adapter\ItemAdapter',
            'api.delete.pre',
            [$this, 'onItemDeletePre']
        );
        $sharedEventManager->attach(
            'Omeka\Api\Adapter\ItemAdapter',
            'api.delete.post',
            [$this, 'onItemDeletePost']
        );
    }

    public function onMvcRenderAddAiHeaders(MvcEvent $event): void
    {
        try {
            $services = $this->getServiceLocator();
            $settings = $services->get('Omeka\Settings');
            if (!(bool) $settings->get('obraa_emit_ai_headers', true)) {
                return;
            }
            if (!(bool) $settings->get('obraa_tdm_reservation', true)) {
                return;
            }

            $routeMatch = $event->getRouteMatch();
            if ($routeMatch === null) {
                return;
            }
            $routeName = (string) $routeMatch->getMatchedRouteName();
            $controller = (string) $routeMatch->getParam('controller');
            if ($routeName !== 'site/resource-id' || !str_contains(strtolower($controller), 'item')) {
                return;
            }

            $response = $event->getResponse();
            if (method_exists($response, 'getHeaders') && !headers_sent()) {
                $headers = $response->getHeaders();
                if (!$headers->has('TDM-Reservation')) {
                    $headers->addHeaderLine('TDM-Reservation', '1');
                    $headers->addHeaderLine('Content-Usage', 'ai=n');
                    $headers->addHeaderLine('X-Robots-Tag', 'noai, noimageai');
                }
            }
        } catch (\Throwable $e) {
            // Never interfere with public Omeka S page rendering
        }
    }

    public function onItemSavePost(Event $event): void
    {
        try {
            $services = $this->getServiceLocator();
            $settings = $services->get('Omeka\Settings');
            if (!(bool) $settings->get('obraa_auto_sync', true)) {
                return;
            }

            $response = $event->getParam('response');
            $entity = $response ? $response->getContent() : null;
            if ($entity === null || !method_exists($entity, 'getId')) {
                return;
            }
            $itemId = (int) $entity->getId();
            /** @var ItemSyncService $syncService */
            $syncService = $services->get(ItemSyncService::class);
            if ($itemId <= 0 || $syncService->isSyncing($itemId)) {
                return;
            }

            $api = $services->get('Omeka\ApiManager');
            /** @var ItemRepresentation $item */
            $item = $api->read('items', $itemId)->getContent();
            $syncService->syncItemRepresentation($item);
        } catch (\Throwable $e) {
            // Never block an Omeka S curator from saving an item
        }
    }

    public function onItemDeletePre(Event $event): void
    {
        try {
            $services = $this->getServiceLocator();
            $settings = $services->get('Omeka\Settings');
            if (!(bool) $settings->get('obraa_tombstone_on_delete', true)) {
                return;
            }

            $request = $event->getParam('request');
            $itemId = $request ? (int) $request->getId() : 0;
            if ($itemId <= 0) {
                return;
            }

            $api = $services->get('Omeka\ApiManager');
            /** @var ItemRepresentation $item */
            $item = $api->read('items', $itemId)->getContent();
            /** @var ItemSyncService $syncService */
            $syncService = $services->get(ItemSyncService::class);
            $pid = $syncService->extractExistingPidForItem($item);
            if ($pid !== null) {
                self::$pendingDeletePids[$itemId] = $pid;
            }
        } catch (\Throwable $e) {
            // Never block an Omeka S deletion
        }
    }

    public function onItemDeletePost(Event $event): void
    {
        try {
            $request = $event->getParam('request');
            $itemId = $request ? (int) $request->getId() : 0;
            if ($itemId <= 0 || empty(self::$pendingDeletePids[$itemId])) {
                return;
            }

            $pid = self::$pendingDeletePids[$itemId];
            unset(self::$pendingDeletePids[$itemId]);

            $services = $this->getServiceLocator();
            /** @var ObraaClient $client */
            $client = $services->get(ObraaClient::class);
            if ($client->hasToken()) {
                $client->tombstone($pid, 'Removed from Omeka S collection');
            }
        } catch (\Throwable $e) {
            // Never throw after item deletion
        }
    }
}
