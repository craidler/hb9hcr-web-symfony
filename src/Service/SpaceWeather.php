<?php

namespace App\Service;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

class SpaceWeather
{
    private const BASE_URL = 'https://services.swpc.noaa.gov/json/';
    private const FRESH_TTL = 3600;   // 1 hour fresh cache
    private const STALE_TTL = 86400;  // 24 hours stale fallback retention

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheItemPoolInterface $cachePool,
        private readonly LoggerInterface $logger,
    ) {}
    public function fetchEndpoint(string $filename, bool $forceRefresh = false): array
    {
        $sanitized = preg_replace('/[^a-zA-Z0-9_]/', '_', $filename);
        $freshKey = 'noaa_swpc_fresh_' . $sanitized;
        $staleKey = 'noaa_swpc_stale_' . $sanitized;

        $freshItem = $this->cachePool->getItem($freshKey);

        if (!$forceRefresh && $freshItem->isHit()) {
            return $freshItem->get();
        }

        try {
            $response = $this->httpClient->request('GET', self::BASE_URL . ltrim($filename, '/'), [
                'timeout' => 5.0,
            ]);

            $data = $response->toArray();

            $freshItem->set($data)->expiresAfter(self::FRESH_TTL);
            $this->cachePool->save($freshItem);

            $staleItem = $this->cachePool->getItem($staleKey);
            $staleItem->set($data)->expiresAfter(self::STALE_TTL);
            $this->cachePool->save($staleItem);

            return $data;
        } catch (Throwable $e) {
            $this->logger->warning('NOAA SWPC API unreachable; attempting stale cache fallback.', [
                'endpoint' => $filename,
                'error' => $e->getMessage(),
            ]);

            $staleItem = $this->cachePool->getItem($staleKey);

            if ($staleItem->isHit()) {
                $freshItem->set($staleItem->get())->expiresAfter(300);
                $this->cachePool->save($freshItem);

                return $staleItem->get();
            }

            return [];
        }
    }

    /**
     * Warms the cache for all space weather endpoints.
     * Returns a map of endpoint => success boolean.
     */
    public function warmCache(): array
    {
        $endpoints = [
            'planetary_k_index_1m.json',
            'boulder_k_index_1m.json',
            'f107_cm_flux.json',
            'solar-radio-flux.json',
            'solar_probabilities.json',
            'solar_regions.json',
            'sunspot_report.json',
            '45-day-forecast.json',
            'predicted_f107cm_flux.json',
            'predicted_fredericksburg_a_index.json',
            'predicted_monthly_sunspot_number.json',
            'edited_events.json',
            'electron_fluence_forecast.json',
            'enlil_time_series.json',
            'icao-space-weather-advisories.json',
            'ovation_aurora_latest.json',
        ];

        $results = [];
        foreach ($endpoints as $endpoint) {
            $data = $this->fetchEndpoint($endpoint, true);
            $results[$endpoint] = !empty($data);
        }

        return $results;
    }

    // --- Ham Radio Propagation Accessors ---

    public function getPlanetaryKIndex(): array
    {
        return $this->fetchEndpoint('planetary_k_index_1m.json');
    }

    public function getLatestPlanetaryKIndex(): ?array
    {
        $data = $this->getPlanetaryKIndex();
        if (empty($data)) {
            return null;
        }

        usort($data, static fn (array $a, array $b): int => strcmp($b['time_tag'] ?? '', $a['time_tag'] ?? ''));

        return $data[0];
    }

    public function getBoulderKIndex(): array
    {
        return $this->fetchEndpoint('boulder_k_index_1m.json');
    }

    public function getSolarFlux(): array
    {
        return $this->fetchEndpoint('f107_cm_flux.json');
    }

    public function getLatestSolarFlux(): ?array
    {
        $data = $this->getSolarFlux();
        if (empty($data)) {
            return null;
        }

        // Sort descending by ISO-8601 time_tag so the newest reading is always at index 0
        usort($data, static fn (array $a, array $b): int => strcmp($b['time_tag'] ?? '', $a['time_tag'] ?? ''));

        return $data[0];
    }

    public function getSolarRadioFlux(): array
    {
        return $this->fetchEndpoint('solar-radio-flux.json');
    }

    public function getSolarProbabilities(): array
    {
        return $this->fetchEndpoint('solar_probabilities.json');
    }

    public function getSolarRegions(): array
    {
        return $this->fetchEndpoint('solar_regions.json');
    }

    public function getSunspotReport(): array
    {
        return $this->fetchEndpoint('sunspot_report.json');
    }

    public function getFortyFiveDayForecast(): array
    {
        return $this->fetchEndpoint('45-day-forecast.json');
    }

    public function getPredictedFlux(): array
    {
        return $this->fetchEndpoint('predicted_f107cm_flux.json');
    }

    public function getPredictedAIndex(): array
    {
        return $this->fetchEndpoint('predicted_fredericksburg_a_index.json');
    }

    public function getPredictedSunspotNumber(): array
    {
        return $this->fetchEndpoint('predicted_monthly_sunspot_number.json');
    }

    public function getEditedEvents(): array
    {
        return $this->fetchEndpoint('edited_events.json');
    }

    public function getElectronFluenceForecast(): array
    {
        return $this->fetchEndpoint('electron_fluence_forecast.json');
    }

    public function getEnlilTimeSeries(): array
    {
        return $this->fetchEndpoint('enlil_time_series.json');
    }

    public function getIcaoAdvisories(): array
    {
        return $this->fetchEndpoint('icao-space-weather-advisories.json');
    }

    public function getOvationAurora(): array
    {
        return $this->fetchEndpoint('ovation_aurora_latest.json');
    }

    /**
     * Convenience helper returning the core ham radio dashboard summary.
     */
    public function getHamPropagationSummary(): array
    {
        return [
            'kp' => $this->getLatestPlanetaryKIndex(),
            'sfi' => $this->getLatestSolarFlux(),
            'probabilities' => $this->getSolarProbabilities()[0] ?? null,
            'forecast_45d' => $this->getFortyFiveDayForecast(),
        ];
    }
}
