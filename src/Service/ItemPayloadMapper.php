<?php
declare(strict_types=1);

namespace Obraa\Service;

/**
 * Maps Omeka S items (Dublin Core metadata + native MediaRepresentation::sha256()
 * and MIME types) into clean < 3 KB dx.obraa.org /api/link/upsert JSON payloads.
 * Never fabricates a sha256 checksum if no media hash exists.
 */
class ItemPayloadMapper
{
    private const VALID_AI_DISCLOSURES = [
        'none',
        'editorial_assist',
        'computational_tool',
        'synthetic',
    ];

    /**
     * Canonicalizes an identifier string to match dx.obraa.org's 12-scheme baseline.
     * Returns null if the string is a local accession number or plain text rather than a standard PID.
     *
     * @return array{pid: string, scheme: string}|null
     */
    public static function canonicalizePid(string $rawPid): ?array
    {
        $clean = trim($rawPid);
        if ($clean === '' || preg_match('/\s/', $clean)) {
            return null;
        }

        $clean = (string) preg_replace('/^https?:\/\/(?:(?:dx\.)?doi\.org\/|(?:api\.)?datacite\.org\/dois\/|dx\.obraa\.org\/|(?:www\.)?obraa\.org\/dx\/)/i', '', $clean);
        $clean = (string) preg_replace('/^https?:\/\/(?:www\.)?n2t\.net\//i', '', $clean);
        $clean = (string) preg_replace('/^https?:\/\/hdl\.handle\.net\//i', 'hdl:', $clean);
        $clean = (string) preg_replace('/^https?:\/\/[^\/]+\/(ark:\/?\d{4,9}\/[\w\-.\+\/]+)/i', '$1', $clean);
        $clean = (string) preg_replace('/^https?:\/\/arxiv\.org\/(?:abs|pdf)\/(.+?)(?:\.pdf)?$/i', 'arxiv:$1', $clean);
        $clean = (string) preg_replace('/^https?:\/\/archive\.softwareheritage\.org\/(swh:[1-9]:.+)$/i', '$1', $clean);
        $clean = (string) preg_replace('/^(?:doi|eidr):/i', '', $clean);
        $clean = (string) preg_replace('/^ark:\/+/i', 'ark:', $clean);
        $clean = (string) preg_replace('/^hdl\//i', 'hdl:', $clean);

        if (preg_match('/^10\.5240\/\S+$/i', $clean)) {
            return ['pid' => $clean, 'scheme' => 'eidr'];
        }
        if (preg_match('/^10\.\d{4,9}\/\S+$/i', $clean)) {
            return ['pid' => $clean, 'scheme' => 'doi'];
        }
        if (preg_match('/^ark:\d{4,9}\/[\w\-.\+\/]+$/i', $clean)) {
            return ['pid' => $clean, 'scheme' => 'ark'];
        }
        if (preg_match('/^swh:[1-9]:(?:cnt|dir|rel|rev|snp):[0-9a-f]+/i', $clean)) {
            return ['pid' => (string) preg_replace('/^swh:/i', 'swh:', $clean), 'scheme' => 'swhid'];
        }
        if (preg_match('/^urn:[a-z0-9][a-z0-9-]{0,31}:\S+$/i', $clean)) {
            return ['pid' => (string) preg_replace('/^urn:/i', 'urn:', $clean), 'scheme' => 'urn'];
        }
        if (preg_match('/^arxiv:(\S+)$/i', $clean, $m)) {
            return ['pid' => 'arxiv:' . $m[1], 'scheme' => 'arxiv'];
        }
        if (preg_match('/^(?:isan:)?((?:[0-9a-f]{4}-){3}[0-9a-f]{4}(?:-[0-9a-z])?(?:-[0-9a-f]{4}-[0-9a-f]{4}(?:-[0-9a-z])?)?)$/i', $clean, $m)) {
            return ['pid' => 'isan:' . strtoupper($m[1]), 'scheme' => 'isan'];
        }
        if (preg_match('/^(?:isrc:)?([A-Z]{2})-?([A-Z0-9]{3})-?(\d{2})-?(\d{5})$/i', $clean, $m)) {
            return ['pid' => sprintf('isrc:%s-%s-%s-%s', strtoupper($m[1]), strtoupper($m[2]), $m[3], $m[4]), 'scheme' => 'isrc'];
        }
        if (preg_match('/^(?:ismn:)?(979-?0-?\d{4,9}-?\d{1,5}-?\d)$/i', $clean, $m)) {
            return ['pid' => 'ismn:' . $m[1], 'scheme' => 'ismn'];
        }
        if (preg_match('/^(?:isbn:)?((?:978|979)-?[1-9]\d{0,4}-?\d{1,7}-?\d{1,7}-?\d|\d{1,5}-\d{1,7}-\d{1,7}-[\dX])$/i', $clean, $m)) {
            return ['pid' => 'isbn:' . strtoupper($m[1]), 'scheme' => 'isbn'];
        }
        if (preg_match('/^(?:issn:)?(\d{4}-\d{3}[\dX])$/i', $clean, $m)) {
            return ['pid' => 'issn:' . strtoupper($m[1]), 'scheme' => 'issn'];
        }
        if (preg_match('/^hdl:[\w.-]+\/\S+$/i', $clean)) {
            return ['pid' => $clean, 'scheme' => 'handle'];
        }

        return null;
    }

    /**
     * Maps MIME type and Dublin Core type into DataCite 4.6 resource_type + OBRAA ARK shoulder.
     *
     * @return array{resource_type: string, shoulder: string}
     */
    public static function mapMediaAndType(?string $mimeType, ?string $dcType = null): array
    {
        $mime = strtolower(trim((string) $mimeType));
        $type = strtolower(trim((string) $dcType));

        if (str_starts_with($mime, 'video/') || str_contains($type, 'moving image') || str_contains($type, 'movingimage') || str_contains($type, 'audiovisual') || str_contains($type, 'film') || str_contains($type, 'video')) {
            return ['resource_type' => 'Audiovisual', 'shoulder' => 'v1'];
        }
        if (str_starts_with($mime, 'audio/') || str_contains($type, 'sound') || str_contains($type, 'audio') || str_contains($type, 'oral history') || str_contains($type, 'music')) {
            return ['resource_type' => 'Sound', 'shoulder' => 'a1'];
        }
        if (str_starts_with($mime, 'image/') || str_contains($type, 'still image') || str_contains($type, 'stillimage') || str_contains($type, 'photograph') || str_contains($type, 'image') || str_contains($type, 'artwork')) {
            return ['resource_type' => 'Image', 'shoulder' => 'm1'];
        }
        if (str_contains($type, 'patent')) {
            return ['resource_type' => 'Patent', 'shoulder' => 'p2'];
        }
        if (str_contains($type, 'dataset') || $mime === 'text/csv' || $mime === 'application/vnd.ms-excel') {
            return ['resource_type' => 'Dataset', 'shoulder' => 'd1'];
        }
        if (str_contains($type, 'software') || str_contains($type, 'notebook') || str_contains($type, 'workflow') || str_contains($type, 'code')) {
            return ['resource_type' => 'Software', 'shoulder' => 's1'];
        }
        if (str_contains($type, 'poster')) {
            return ['resource_type' => 'Poster', 'shoulder' => 'p1'];
        }
        if (str_contains($type, 'presentation') || str_contains($type, 'slides')) {
            return ['resource_type' => 'Presentation', 'shoulder' => 'p1'];
        }
        if (str_contains($type, 'proceeding')) {
            return ['resource_type' => 'ConferenceProceeding', 'shoulder' => 'p1'];
        }
        if (str_contains($type, 'conference')) {
            return ['resource_type' => 'ConferencePaper', 'shoulder' => 'p1'];
        }
        if (str_contains($type, 'thesis') || str_contains($type, 'dissertation')) {
            return ['resource_type' => 'Dissertation', 'shoulder' => 'p1'];
        }
        if (str_contains($type, 'report')) {
            return ['resource_type' => 'Report', 'shoulder' => 'p1'];
        }
        if (str_contains($type, 'journal') || str_contains($type, 'article')) {
            return ['resource_type' => 'JournalArticle', 'shoulder' => 'p1'];
        }
        if (str_contains($type, 'collection')) {
            return ['resource_type' => 'Collection', 'shoulder' => 'p1'];
        }
        if (str_contains($type, 'book')) {
            return ['resource_type' => 'Book', 'shoulder' => 'p1'];
        }
        if ($mime === 'application/pdf' || str_contains($type, 'text') || str_contains($type, 'manuscript') || str_contains($type, 'document')) {
            return ['resource_type' => 'Text', 'shoulder' => 'p1'];
        }

        return ['resource_type' => 'Other', 'shoulder' => 'z1'];
    }

    public static function normalizeDate(?string $raw): ?string
    {
        $clean = trim((string) $raw);
        if ($clean === '') {
            return null;
        }
        if (preg_match('/^\d{4}$/', $clean)) {
            return $clean . '-01-01';
        }
        if (preg_match('/^\d{4}-\d{2}$/', $clean)) {
            return $clean . '-01';
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T/i', $clean, $m)) {
            return $m[1];
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean)) {
            return $clean;
        }
        return null;
    }

    /**
     * Pure-array payload builder (easily unit-tested without an Omeka S runtime).
     *
     * @param array<string, mixed> $itemData
     * @return array<string, mixed>|null
     */
    public static function buildFromArray(array $itemData): ?array
    {
        if (empty($itemData['is_public'])) {
            return null;
        }

        $url = trim((string) ($itemData['url'] ?? ''));
        if (!ObraaClient::isPublicHttpUrl($url)) {
            return null;
        }

        $existingPid = !empty($itemData['existing_pid']) ? self::canonicalizePid((string) $itemData['existing_pid']) : null;
        $autoMint = !empty($itemData['auto_mint_ark']);

        $rawSha = strtolower(trim((string) ($itemData['sha256'] ?? '')));
        $validSha256 = preg_match('/^[a-f0-9]{64}$/', $rawSha) ? $rawSha : null;

        // If no existing PID, only proceed if auto-mint is enabled AND a real SHA-256 is present
        if ($existingPid === null && (!$autoMint || $validSha256 === null)) {
            return null;
        }

        $mappedType = self::mapMediaAndType(
            isset($itemData['media_type']) ? (string) $itemData['media_type'] : null,
            isset($itemData['dc_type']) ? (string) $itemData['dc_type'] : null
        );

        $title = substr(trim((string) ($itemData['title'] ?? '')), 0, 400);
        if ($title === '') {
            $title = $existingPid !== null ? $existingPid['pid'] : 'Untitled Collection Item';
        }

        $creators = [];
        foreach ((array) ($itemData['creators'] ?? []) as $c) {
            $name = trim((string) $c);
            if ($name !== '') {
                $creators[] = $name;
            }
        }
        $publisher = substr(trim((string) ($itemData['publisher'] ?? '')), 0, 240);
        // dx.obraa.org requires at least one creator when auto-minting an institutional ARK
        if (empty($creators) && $existingPid === null) {
            $creators[] = $publisher !== '' ? $publisher : 'Unknown Creator';
        }

        $releaseDate = self::normalizeDate(isset($itemData['date']) ? (string) $itemData['date'] : null);
        $aiDisclosure = (string) ($itemData['ai_disclosure'] ?? 'none');
        if (!in_array($aiDisclosure, self::VALID_AI_DISCLOSURES, true)) {
            $aiDisclosure = 'none';
        }

        $payload = [
            'url' => $url,
            'title' => $title,
            'resource_type' => $mappedType['resource_type'],
            'tdm_reservation' => ($itemData['tdm_reservation'] ?? true) !== false,
            'ai_disclosure' => $aiDisclosure,
            'source_platform' => 'omeka',
        ];

        if ($existingPid !== null) {
            $payload['pid'] = $existingPid['pid'];
            $payload['scheme'] = $existingPid['scheme'];
        } else {
            $payload['shoulder'] = $mappedType['shoulder'];
        }

        if (!empty($creators)) {
            $payload['creators'] = $creators;
        }
        if ($releaseDate !== null) {
            $payload['release_date'] = $releaseDate;
        }
        $description = substr(trim((string) ($itemData['description'] ?? '')), 0, 2048);
        if ($description !== '') {
            $payload['description'] = $description;
        }
        if ($publisher !== '') {
            $payload['publisher'] = $publisher;
        }
        $license = substr(trim((string) ($itemData['license'] ?? '')), 0, 120);
        if ($license !== '') {
            $payload['license'] = $license;
        }
        if ($validSha256 !== null) {
            $payload['sha256'] = $validSha256;
        }
        $language = substr(trim((string) ($itemData['language'] ?? '')), 0, 16);
        if ($language !== '') {
            $payload['language_tag'] = $language;
        }
        $subjects = [];
        foreach ((array) ($itemData['subjects'] ?? []) as $subj) {
            $s = substr(trim((string) $subj), 0, 120);
            if ($s !== '') {
                $subjects[] = $s;
            }
        }
        if (!empty($subjects)) {
            $payload['subjects'] = array_slice(array_values(array_unique($subjects)), 0, 30);
        }
        if (!empty($itemData['dry_run'])) {
            $payload['dryRun'] = true;
        }

        return $payload;
    }

    /**
     * Builds an OBRAA payload directly from an Omeka S ItemRepresentation.
     *
     * @param object $item Omeka\Api\Representation\ItemRepresentation
     * @param array<string, mixed> $options
     * @return array<string, mixed>|null
     */
    public static function buildFromOmekaItem(object $item, array $options = []): ?array
    {
        if (!method_exists($item, 'isPublic') || !$item->isPublic()) {
            return null;
        }

        $siteSlug = trim((string) ($options['site_slug'] ?? ''));
        if ($siteSlug === '' && method_exists($item, 'sites')) {
            foreach ($item->sites() as $site) {
                if (method_exists($site, 'isPublic') && $site->isPublic() && method_exists($site, 'slug')) {
                    $siteSlug = (string) $site->slug();
                    break;
                }
            }
        }
        if ($siteSlug === '') {
            return null;
        }

        $publicBaseUrl = rtrim(trim((string) ($options['public_base_url'] ?? '')), '/');
        $url = '';
        if ($publicBaseUrl !== '' && method_exists($item, 'id')) {
            $url = $publicBaseUrl . '/s/' . rawurlencode($siteSlug) . '/item/' . (int) $item->id();
        } elseif (method_exists($item, 'siteUrl')) {
            $url = (string) $item->siteUrl($siteSlug, true);
        }

        $creators = [];
        $creatorVals = $item->value('dcterms:creator', ['all' => true]);
        if (is_array($creatorVals)) {
            foreach ($creatorVals as $cv) {
                $name = trim((string) $cv->value());
                if ($name !== '') {
                    $creators[] = $name;
                }
            }
        }

        $primaryMedia = method_exists($item, 'primaryMedia') ? $item->primaryMedia() : null;
        $sha256 = ($primaryMedia !== null && method_exists($primaryMedia, 'sha256')) ? trim((string) $primaryMedia->sha256()) : '';
        $mediaType = ($primaryMedia !== null && method_exists($primaryMedia, 'mediaType')) ? trim((string) $primaryMedia->mediaType()) : '';

        // If primaryMedia is an oEmbed/IIIF link with no file hash, scan remaining media for a real uploaded file SHA-256
        if (!preg_match('/^[a-f0-9]{64}$/i', $sha256) && method_exists($item, 'media')) {
            foreach ((array) $item->media() as $media) {
                if (is_object($media) && method_exists($media, 'sha256')) {
                    $candidateSha = trim((string) $media->sha256());
                    if (preg_match('/^[a-f0-9]{64}$/i', $candidateSha)) {
                        $sha256 = $candidateSha;
                        if ($mediaType === '' && method_exists($media, 'mediaType')) {
                            $mediaType = trim((string) $media->mediaType());
                        }
                        break;
                    }
                }
            }
        }

        $dcDate = $item->value('dcterms:date');
        $dcType = $item->value('dcterms:type');
        $dcPublisher = $item->value('dcterms:publisher');
        $dcLicense = $item->value('dcterms:license') ?: $item->value('dcterms:rights');
        $dcLanguage = $item->value('dcterms:language');
        $subjects = [];
        $subjectVals = $item->value('dcterms:subject', ['all' => true]);
        if (is_array($subjectVals)) {
            foreach ($subjectVals as $sv) {
                $val = trim((string) $sv->value());
                if ($val !== '') {
                    $subjects[] = $val;
                }
            }
        }

        return self::buildFromArray([
            'is_public' => true,
            'url' => $url,
            'existing_pid' => $options['existing_pid'] ?? null,
            'auto_mint_ark' => !empty($options['auto_mint_ark']),
            'title' => method_exists($item, 'displayTitle') ? (string) $item->displayTitle() : '',
            'description' => method_exists($item, 'displayDescription') ? (string) $item->displayDescription() : '',
            'creators' => $creators,
            'date' => $dcDate ? (string) $dcDate->value() : '',
            'dc_type' => $dcType ? (string) $dcType->value() : '',
            'publisher' => $dcPublisher ? (string) $dcPublisher->value() : '',
            'license' => $dcLicense ? (string) ($dcLicense->uri() ?: $dcLicense->value()) : '',
            'language' => $dcLanguage ? (string) $dcLanguage->value() : '',
            'subjects' => $subjects,
            'sha256' => $sha256,
            'media_type' => $mediaType,
            'tdm_reservation' => ($options['tdm_reservation'] ?? true) !== false,
            'ai_disclosure' => (string) ($options['ai_disclosure'] ?? 'none'),
            'dry_run' => !empty($options['dry_run']),
        ]);
    }
}
