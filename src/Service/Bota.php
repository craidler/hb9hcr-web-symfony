<?php

namespace App\Service;

use App\Dto\Bota\Log;
use App\Dto\Bota\Bunker;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class Bota
{
    public function __construct(
        #[Target('wwbota.api.client')]
        private HttpClientInterface $wwbotaApiClient,
        #[Target('wwbota.auth.client')]
        private HttpClientInterface $wwbotaAuthClient,
        private SerializerInterface $serializer,
        private CacheInterface $cache,
        private string $wwbotaUsername,
        private string $wwbotaPassword,
    ) {}

    public function getLogs(array $queryParams = []): array
    {
        $response = $this->wwbotaApiClient->request('GET', '/logs/activator', [
            'auth_bearer' => $this->getToken(),
            'query' => $queryParams,
        ]);

        return $this->serializer->deserialize(
            $response->getContent(),
            Log::class . '[]',
            'json'
        );
    }

    public function getObjects(): array
    {
        $serialized = $this->cache->get('wwbota_api_bunkers', function (ItemInterface $item): string {
            $response = $this->wwbotaApiClient->request('GET', '/bunkers', [
                'auth_bearer' => $this->getToken(),
                'query' => [
                    'scheme' => 'HBBOTA',
                ],
            ]);

            $item->expiresAfter(3600);
            return $response->getContent();
        });

        return $this->serializer->deserialize(
            $serialized,
            Bunker::class . '[]',
            'json'
        );
    }

    public function getOperations(): array
    {
        return json_decode($this->cache->get('wwbota_operations', function (ItemInterface $item): string {
            $operations = require __DIR__ . '/../../config/wwbota/operations.php';

            usort($operations, function ($a, $b) {
                return strcmp($a['name'], $b['name']);
            });

            return json_encode($operations);
        }));
    }

    public function getToken(): string
    {
        return $this->cache->get('wwbota_api_token', function (ItemInterface $item): string {
            // Adjust '/auth/login' and JSON keys to match the ReDoc Auth section
            $response = $this->wwbotaAuthClient->request('POST', '/wp-json/wwbota/v1/token', [
                'json' => [
                    'username' => $this->wwbotaUsername,
                    'password' => $this->wwbotaPassword,
                ],
            ]);

            $data = $response->toArray();

            // Cache slightly less than the token's actual lifetime (e.g., 55 mins for a 1-hour token)
            $expiresIn = $data['expires_in'] ?? 3600;
            $item->expiresAfter(max(60, $expiresIn - 300));

            // Adjust 'access_token' if the API returns 'token' or 'jwt'
            return $data['token'];
        });
    }
}