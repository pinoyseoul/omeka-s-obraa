<?php
declare(strict_types=1);

namespace Obraa\Job;

use Obraa\Service\ItemSyncService;
use Omeka\Job\AbstractJob;

/**
 * Background job that backfills all existing public Omeka S items to OBRAA
 * with 250ms pacing to respect partner rate limits.
 */
class SyncItems extends AbstractJob
{
    public function perform(): void
    {
        $services = $this->getServiceLocator();
        $api = $services->get('Omeka\ApiManager');
        $logger = $services->get('Omeka\Logger');
        /** @var ItemSyncService $syncService */
        $syncService = $services->get(ItemSyncService::class);

        $dryRun = (bool) $this->getArg('dry_run', false);
        $page = 1;
        $perPage = 50;
        $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'dry_run' => 0, 'skipped' => 0, 'error' => 0];

        while (true) {
            if ($this->shouldStop()) {
                $logger->notice('OBRAA SyncItems job stopped by administrator.');
                break;
            }

            $response = $api->search('items', [
                'is_public' => true,
                'page' => $page,
                'per_page' => $perPage,
            ]);
            $items = $response->getContent();
            if (empty($items)) {
                break;
            }

            foreach ($items as $item) {
                if ($this->shouldStop()) {
                    break 2;
                }
                $res = $syncService->syncItemRepresentation($item, $dryRun);
                $action = (string) ($res['action'] ?? 'error');
                $counts[$action] = ($counts[$action] ?? 0) + 1;
                usleep(250000);
            }

            if (count($items) < $perPage) {
                break;
            }
            $page++;
        }

        $logger->info('OBRAA SyncItems completed: ' . json_encode($counts));
    }
}
