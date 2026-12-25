<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Service/ObraaClient.php';
require_once dirname(__DIR__) . '/src/Service/ItemPayloadMapper.php';

use Obraa\Service\ItemPayloadMapper;
use Obraa\Service\ObraaClient;

$passed = 0;
$failed = 0;

function assertSameValue($expected, $actual, string $label): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label} (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")\n";
    }
}

// 1. Token masking and SSRF private URL guard
assertSameValue('ob_partner_***9876', ObraaClient::maskToken('ob_partner_secret9876'), 'masks partner token safely');
assertSameValue(true, ObraaClient::isPublicHttpUrl('https://collection.museum.org/s/archive/item/42'), 'accepts public https URL');
assertSameValue(false, ObraaClient::isPublicHttpUrl('http://localhost:8080/s/default/item/1'), 'rejects localhost URL');
assertSameValue(false, ObraaClient::isPublicHttpUrl('http://192.168.1.20/s/default/item/1'), 'rejects RFC1918 LAN IP');
assertSameValue(false, ObraaClient::isPublicHttpUrl('https://omeka.internal/s/default/item/1'), 'rejects .internal host');

// 2. PID canonicalization and local accession rejection
assertSameValue(null, ItemPayloadMapper::canonicalizePid('Box 4, Folder 12'), 'ignores local museum accession string');
assertSameValue(
    ['pid' => '10.5281/zenodo.11192206', 'scheme' => 'doi'],
    ItemPayloadMapper::canonicalizePid('https://doi.org/10.5281/zenodo.11192206'),
    'canonicalizes DOI URL'
);
assertSameValue(
    ['pid' => 'ark:67531/metapth346554', 'scheme' => 'ark'],
    ItemPayloadMapper::canonicalizePid('https://digital.library.unt.edu/ark:/67531/metapth346554'),
    'canonicalizes embedded institutional ARK URL'
);
assertSameValue(
    ['pid' => 'isan:0000-0003-F322-0000-E-0000-0000-W', 'scheme' => 'isan'],
    ItemPayloadMapper::canonicalizePid('0000-0003-F322-0000-E-0000-0000-W'),
    'canonicalizes ISAN'
);

// 3. Item payload mapping: private items skipped, no sha256 fabrication, MIME -> resource_type + shoulder
assertSameValue(null, ItemPayloadMapper::buildFromArray(['is_public' => false, 'url' => 'https://museum.org/item/1', 'existing_pid' => '10.1234/a']), 'skips private item');

$existingNoSha = ItemPayloadMapper::buildFromArray([
    'is_public' => true,
    'url' => 'https://museum.org/s/archive/item/10',
    'existing_pid' => '10.1234/photo-10',
    'title' => 'Archival Photograph 1924',
    'creators' => ['Maria Santos'],
    'date' => '1924-05',
    'media_type' => 'image/jpeg',
    'sha256' => '',
]);
assertSameValue('Image', $existingNoSha['resource_type'] ?? null, 'maps image/jpeg to Image');
assertSameValue('1924-05-01', $existingNoSha['release_date'] ?? null, 'normalizes YYYY-MM to YYYY-MM-01');
assertSameValue(false, array_key_exists('sha256', $existingNoSha ?? []), 'never fabricates sha256 when missing');
assertSameValue('omeka', $existingNoSha['source_platform'] ?? null, 'sets source_platform to omeka');

$validSha = str_repeat('a', 64);
$autoMintPayload = ItemPayloadMapper::buildFromArray([
    'is_public' => true,
    'url' => 'https://museum.org/s/archive/item/11',
    'auto_mint_ark' => true,
    'title' => 'Oral History Interview',
    'media_type' => 'audio/mpeg',
    'sha256' => $validSha,
]);
assertSameValue('Sound', $autoMintPayload['resource_type'] ?? null, 'maps audio/mpeg to Sound');
assertSameValue('a1', $autoMintPayload['shoulder'] ?? null, 'assigns a1 audio shoulder for auto-mint');
assertSameValue($validSha, $autoMintPayload['sha256'] ?? null, 'passes real native sha256');
assertSameValue(['Unknown Creator'], $autoMintPayload['creators'] ?? null, 'falls back to Unknown Creator when auto-minting without dcterms:creator');
assertSameValue(false, array_key_exists('pid', $autoMintPayload ?? []), 'omits pid when auto-minting');

// 4. Self-healing 409 IMMUTABLE_INITIAL_FINGERPRINT retries without sha256
$seenPayloads = [];
$clientImmutable = new ObraaClient(
    'ob_partner_test1234',
    'https://dx.example',
    10,
    static function (string $method, string $url, array $headers, ?string $body) use (&$seenPayloads): array {
        $decoded = json_decode((string) $body, true);
        $seenPayloads[] = $decoded;
        if (count($seenPayloads) === 1) {
            return ['status' => 409, 'body' => json_encode(['data' => ['code' => 'IMMUTABLE_INITIAL_FINGERPRINT']]), 'headers' => []];
        }
        return ['status' => 200, 'body' => json_encode(['status' => 'updated', 'link' => ['pid' => '10.1234/photo-10']]), 'headers' => []];
    },
    1,
    [1]
);
$resHeal = $clientImmutable->upsert([
    'pid' => '10.1234/photo-10',
    'url' => 'https://museum.org/s/archive/item/10',
    'sha256' => str_repeat('b', 64),
]);
assertSameValue(true, $resHeal['ok'] ?? null, '409 immutable sha256 heals cleanly');
assertSameValue('updated', $resHeal['action'] ?? null, 'reads live dx.obraa.org status: updated');
assertSameValue(true, $resHeal['healedImmutableSha256'] ?? null, 'flags healedImmutableSha256');
assertSameValue(false, array_key_exists('sha256', $seenPayloads[1] ?? []), 'second attempt omits sha256');

// 5. Self-healing 409 DUPLICATE_FINGERPRINT returns existingSlug
$clientDup = new ObraaClient(
    'ob_partner_test1234',
    'https://dx.example',
    10,
    static fn (): array => [
        'status' => 409,
        'body' => json_encode(['data' => ['code' => 'DUPLICATE_FINGERPRINT', 'existingSlug' => 'ark:35919/m1existing']]),
        'headers' => [],
    ]
);
$resDup = $clientDup->upsert(['url' => 'https://museum.org/s/archive/item/12', 'sha256' => $validSha]);
assertSameValue(true, $resDup['ok'] ?? null, '409 duplicate fingerprint heals cleanly');
assertSameValue('ark:35919/m1existing', $resDup['pid'] ?? null, 'returns existingSlug for write-back');

// 6. HTTP 429 retry + tombstone
$attempts = 0;
$clientRetry = new ObraaClient(
    'ob_partner_test1234',
    'https://dx.example',
    10,
    static function () use (&$attempts): array {
        $attempts++;
        if ($attempts === 1) {
            return ['status' => 429, 'body' => json_encode(['message' => 'Too Many Requests']), 'headers' => ['Retry-After' => '0']];
        }
        return ['status' => 200, 'body' => json_encode(['success' => true, 'status' => 'tombstoned']), 'headers' => []];
    },
    2,
    [1, 1]
);
$resTomb = $clientRetry->tombstone('https://doi.org/10.1234/photo-10', 'Withdrawn by archive');
assertSameValue(true, $resTomb['ok'] ?? null, 'tombstone retries 429 and succeeds');
assertSameValue(2, $attempts, 'retried once after 429');

echo "\nTotal: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
