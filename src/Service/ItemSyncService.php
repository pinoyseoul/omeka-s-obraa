<?php
declare(strict_types=1);

namespace Obraa\Service;

use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Settings\Settings;

/**
 * Dedicated Omeka S item sync service usable identically from web event hooks
 * and CLI background jobs (SyncItems).
 */
class ItemSyncService
{
    /** @var array<int, bool> Prevents infinite recursion when writing back a newly minted ARK */
    private static array $syncingItemIds = [];

    private ObraaClient $client;
    private Settings $settings;
    private ApiManager $api;

    public function __construct(ObraaClient $client, Settings $settings, ApiManager $api)
    {
        $this->client = $client;
        $this->settings = $settings;
        $this->api = $api;
    }

    public function isSyncing(int $itemId): bool
    {
        return !empty(self::$syncingItemIds[$itemId]);
    }

    /**
     * Checks PersistentIdentifiers module (if installed) and configured metadata properties.
     */
    public function extractExistingPidForItem(ItemRepresentation $item): ?string
    {
        // 1. Seamless interop with omeka-s-modules/PersistentIdentifiers if installed
        try {
            $pidItems = $this->api->search('pid_items', ['item_id' => $item->id()])->getContent();
            if (is_array($pidItems) && !empty($pidItems[0]) && method_exists($pidItems[0], 'pid')) {
                $officialPid = trim((string) $pidItems[0]->pid());
                if ($officialPid !== '') {
                    $parsed = ItemPayloadMapper::canonicalizePid($officialPid);
                    if ($parsed !== null) {
                        return $parsed['pid'];
                    }
                }
            }
        } catch (\Throwable $e) {
            // PersistentIdentifiers module not installed; continue to metadata properties
        }

        // 2. Configured Omeka S metadata properties
        $rawProps = (string) $this->settings->get('obraa_properties', 'dcterms:identifier, bibo:doi, bibo:isbn, bibo:issn');
        $terms = array_values(array_filter(array_map('trim', explode(',', $rawProps))));
        if (empty($terms)) {
            $terms = ['dcterms:identifier'];
        }

        foreach ($terms as $term) {
            $values = $item->value($term, ['all' => true]);
            if (!is_array($values)) {
                continue;
            }
            foreach ($values as $value) {
                $uri = method_exists($value, 'uri') ? trim((string) $value->uri()) : '';
                $literal = trim((string) $value->value());
                $candidate = $uri !== '' ? $uri : $literal;
                $parsed = ItemPayloadMapper::canonicalizePid($candidate);
                if ($parsed !== null) {
                    return $parsed['pid'];
                }
            }
        }

        return null;
    }

    /**
     * Syncs a single public Omeka S ItemRepresentation to OBRAA, and safely appends
     * any newly minted OBRAA ARK back to dcterms:identifier without overwriting existing values.
     *
     * @return array<string, mixed>
     */
    public function syncItemRepresentation(ItemRepresentation $item, bool $dryRun = false): array
    {
        if (!$this->client->hasToken()) {
            return ['ok' => false, 'action' => 'skipped', 'error' => 'OBRAA API token not configured.'];
        }

        $itemId = (int) $item->id();
        $existingPid = $this->extractExistingPidForItem($item);
        $autoMint = (bool) $this->settings->get('obraa_auto_mint_ark', false);

        $payload = ItemPayloadMapper::buildFromOmekaItem($item, [
            'existing_pid' => $existingPid,
            'auto_mint_ark' => $autoMint,
            'public_base_url' => (string) $this->settings->get('obraa_public_base_url', ''),
            'site_slug' => (string) $this->settings->get('obraa_site_slug', ''),
            'tdm_reservation' => (bool) $this->settings->get('obraa_tdm_reservation', true),
            'ai_disclosure' => (string) $this->settings->get('obraa_ai_disclosure', 'none'),
            'dry_run' => $dryRun,
        ]);

        if ($payload === null) {
            return ['ok' => true, 'action' => 'skipped', 'error' => 'Item is private, has no public site URL, or has no PID with auto-mint disabled.'];
        }

        $result = $this->client->upsert($payload, $dryRun);

        // If a new ARK was minted (or healed via existingSlug), append it safely to dcterms:identifier
        $returnedPid = (string) ($result['pid'] ?? '');
        if (!$dryRun && $result['ok'] && $existingPid === null && $returnedPid !== '' && $itemId > 0) {
            if (!$this->itemAlreadyHasIdentifier($item, $returnedPid)) {
                $this->appendMintedPidToItem($itemId, $returnedPid);
            }
        }

        return $result;
    }

    private function itemAlreadyHasIdentifier(ItemRepresentation $item, string $pid): bool
    {
        $target = strtolower(trim($pid));
        $values = $item->value('dcterms:identifier', ['all' => true]);
        if (!is_array($values)) {
            return false;
        }
        foreach ($values as $value) {
            $literal = strtolower(trim((string) $value->value()));
            $uri = method_exists($value, 'uri') ? strtolower(trim((string) $value->uri())) : '';
            if ($literal === $target || $uri === $target) {
                return true;
            }
        }
        return false;
    }

    /**
     * Appends a newly minted OBRAA ARK to dcterms:identifier using collectionAction => append
     * so existing museum accession numbers are never overwritten.
     */
    private function appendMintedPidToItem(int $itemId, string $pid): void
    {
        self::$syncingItemIds[$itemId] = true;
        try {
            $props = $this->api->search('properties', ['term' => 'dcterms:identifier'])->getContent();
            if (empty($props[0])) {
                return;
            }
            $propertyId = (int) $props[0]->id();
            $this->api->update(
                'items',
                $itemId,
                [
                    'dcterms:identifier' => [
                        [
                            'type' => 'literal',
                            'property_id' => $propertyId,
                            '@value' => $pid,
                        ],
                    ],
                ],
                [],
                [
                    'isPartial' => true,
                    'collectionAction' => 'append',
                ]
            );
        } catch (\Throwable $e) {
            // Never fail item save if write-back cannot run
        } finally {
            unset(self::$syncingItemIds[$itemId]);
        }
    }
}
