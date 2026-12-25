<?php
declare(strict_types=1);

namespace Obraa\Service;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

class ObraaClientFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null): ObraaClient
    {
        $settings = $services->get('Omeka\Settings');

        $token = (string) $settings->get('obraa_api_token', '');
        $apiUrl = (string) $settings->get('obraa_api_url', ObraaClient::DEFAULT_API_URL);
        $timeout = (int) $settings->get('obraa_timeout_seconds', 10);

        $httpClient = $services->has('Omeka\HttpClient') ? $services->get('Omeka\HttpClient') : null;
        $httpRequest = null;

        if ($httpClient !== null) {
            $httpRequest = static function (
                string $method,
                string $url,
                array $headers,
                ?string $body,
                int $timeoutSeconds
            ) use ($httpClient): array {
                try {
                    $client = clone $httpClient;
                    $client->resetParameters();
                    $client->setUri($url);
                    $client->setMethod($method);
                    $client->setOptions(['timeout' => $timeoutSeconds]);
                    $client->setHeaders($headers);
                    if ($body !== null) {
                        $client->setRawBody($body);
                    }
                    $response = $client->send();
                    $respHeaders = [];
                    foreach ($response->getHeaders() as $h) {
                        $respHeaders[strtolower($h->getFieldName())] = $h->getFieldValue();
                    }
                    return [
                        'status' => (int) $response->getStatusCode(),
                        'body' => (string) $response->getBody(),
                        'headers' => $respHeaders,
                    ];
                } catch (\Throwable $e) {
                    return ['status' => 0, 'body' => '', 'headers' => []];
                }
            };
        }

        return new ObraaClient($token, $apiUrl, $timeout, $httpRequest);
    }
}
