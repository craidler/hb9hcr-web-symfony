<?php

namespace App\Service;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

class Propagation
{
    private const BASE_URL = 'https://services.swpc.noaa.gov/json/';
    private const FRESH_TTL = 3600;   // 1 hour fresh cache
    private const STALE_TTL = 86400;  // 24 hours stale fallback retention
    private const EARTH_RADIUS_KM = 6371.0;
    private const M3000_FACTOR = 3.0;

    private const BANDS_MHZ = [
        '80m' => 3.573,
        '40m' => 7.074,
        '30m' => 10.136,
        '20m' => 14.074,
        '17m' => 18.100,
        '15m' => 21.074,
        '12m' => 24.915,
        '10m' => 28.074,
        '6m'  => 50.313,
    ];

    // Codan 9350 (2.47m vertical on vehicle chassis) approximate radiation efficiency & gain
    // Accounts for base coil I^2R losses + typical ~3-5 ohm vehicle ground loss
    private const CODAN_9350_BANDS = [
        '80m' => ['freq' => 3.573,  'efficiency' => 0.025, 'gain_dbi' => -15.5], // Heavy base loading loss
        '40m' => ['freq' => 7.074,  'efficiency' => 0.120, 'gain_dbi' => -8.5],  // Moderate coil loss
        '30m' => ['freq' => 10.136, 'efficiency' => 0.280, 'gain_dbi' => -4.8],
        '20m' => ['freq' => 14.074, 'efficiency' => 0.480, 'gain_dbi' => -2.2],  // Strong mobile DX band
        '17m' => ['freq' => 18.100, 'efficiency' => 0.620, 'gain_dbi' => -0.9],
        '15m' => ['freq' => 21.074, 'efficiency' => 0.720, 'gain_dbi' => -0.1],
        '12m' => ['freq' => 24.915, 'efficiency' => 0.780, 'gain_dbi' => 0.4],
        '10m' => ['freq' => 28.074, 'efficiency' => 0.820, 'gain_dbi' => 0.8],   // Near full 1/4-wave
    ];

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
     * @param float $txWatts          Transceiver output (Codan 9350 max: 125W PEP voice, ~35W digital)
     * @param float $takeoffAngleDeg  Peak vertical radiation lobe over truck body (~18-22 deg)
     * @param bool  $hasNvisKit       True if horizontal NVIS whip extension is deployed
     */
    public function calculateMobilePropagation(
        float $txWatts = 100.0,
        float $takeoffAngleDeg = 20.0,
        bool $hasNvisKit = false
    ): array {
        $summary = $this->getHamPropagationSummary();

        $sfi = (float) ($summary['sfi']['flux'] ?? 70.0);
        $kp  = (float) ($summary['kp']['kp_index'] ?? $summary['kp']['estimated_kp'] ?? 2.0);

        // 1. Critical frequency foF2 (MHz) & geomagnetic storm penalty
        $stormPenalty = 1.0 - (0.06 * max(0.0, $kp - 2.0));
        $foF2 = max(1.5, (4.0 + 0.032 * max(0.0, $sfi - 60.0)) * $stormPenalty);

        // 2. Virtual F2 height (km) & MUF(3000)
        $heightKm = 250.0 + (0.4 * $sfi) + (12.0 * $kp);
        $muf3000 = $foF2 * self::M3000_FACTOR;

        // 3. Daytime D-layer absorption floor (LUF)
        $luf = max(1.8, (0.025 * $sfi) + (0.4 * $kp));

        // 4. Max single-hop distance for a truck-mounted vertical (~20 deg takeoff lobe)
        $maxSingleHopKm = $this->calculateHopDistance($heightKm, $takeoffAngleDeg);

        $bands = [];
        foreach (self::CODAN_9350_BANDS as $band => $spec) {
            $freq = $spec['freq'];
            $radiatedWatts = $txWatts * $spec['efficiency'];
            $erpWatts = $txWatts * (10 ** ($spec['gain_dbi'] / 10));

            $bands[$band] = $this->evaluateMobileBand(
                $freq,
                $foF2,
                $muf3000,
                $luf,
                $heightKm,
                $maxSingleHopKm,
                $radiatedWatts,
                $erpWatts,
                $spec['gain_dbi'],
                $hasNvisKit
            );
        }

        return [
            'antenna' => [
                'model' => 'Codan 9350',
                'tx_power_w' => $txWatts,
                'peak_lobe_deg' => $takeoffAngleDeg,
                'nvis_kit_deployed' => $hasNvisKit,
            ],
            'ionosphere' => [
                'fof2_mhz' => round($foF2, 2),
                'muf_3000_mhz' => round($muf3000, 2),
                'luf_mhz' => round($luf, 2),
                'f2_height_km' => round($heightKm, 1),
                'max_single_hop_km' => round($maxSingleHopKm, 1),
            ],
            'bands' => $bands,
        ];
    }

    private function evaluateMobileBand(
        float $freqMhz,
        float $foF2,
        float $muf3000,
        float $luf,
        float $heightKm,
        float $maxSingleHopKm,
        float $radiatedWatts,
        float $erpWatts,
        float $gainDbi,
        bool $hasNvisKit
    ): array {
        $baseMetrics = [
            'frequency_mhz' => $freqMhz,
            'antenna_gain_dbi' => $gainDbi,
            'radiated_power_w' => round($radiatedWatts, 1),
            'erp_w' => round($erpWatts, 1),
        ];

        // Case 1: Below foF2 (NVIS zone)
        if ($freqMhz <= $foF2) {
            // Vertical whip has an overhead radiation null (0-350 km dead zone despite foF2)
            $effectiveSkipKm = $hasNvisKit ? 0.0 : 280.0;
            $status = match (true) {
                $freqMhz < $luf => 'weak_high_absorption',
                !$hasNvisKit => 'open_regional_overhead_null',
                default => 'open_nvis',
            };

            return array_merge($baseMetrics, [
                'status' => $status,
                'skip_distance_km' => $effectiveSkipKm,
                'max_single_hop_km' => round($maxSingleHopKm, 1),
            ]);
        }

        // Case 2: Above MUF(3000) -> escapes into space
        if ($freqMhz > $muf3000) {
            return array_merge($baseMetrics, [
                'status' => 'closed_above_muf',
                'skip_distance_km' => null,
                'max_single_hop_km' => null,
            ]);
        }

        // Case 3: Skywave DX via Secant Law
        $sinPhi = sqrt(1.0 - (($foF2 / $freqMhz) ** 2));
        $phiCrit = asin($sinPhi);
        $cosAlpha = ((self::EARTH_RADIUS_KM + $heightKm) / self::EARTH_RADIUS_KM) * $sinPhi;

        if ($cosAlpha >= 1.0) {
            return array_merge($baseMetrics, [
                'status' => 'closed_escape',
                'skip_distance_km' => null,
                'max_single_hop_km' => null,
            ]);
        }

        $alphaMin = acos($cosAlpha);
        $theta = (M_PI / 2.0) - $alphaMin - $phiCrit;
        $skipDistanceKm = max(0.0, 2.0 * self::EARTH_RADIUS_KM * $theta);

        // If skip distance exceeds the vertical whip's single-hop reach, a 2-hop path is required
        $hopsRequired = ($skipDistanceKm > $maxSingleHopKm) ? 2 : 1;

        $status = match (true) {
            $radiatedWatts < 5.0 && $freqMhz < $luf => 'unusable_coil_loss_and_absorption',
            $freqMhz < $luf => 'marginal_d_layer_absorption',
            $hopsRequired > 1 => 'open_multihop_dx',
            default => 'open_single_hop_dx',
        };

        return array_merge($baseMetrics, [
            'status' => $status,
            'skip_distance_km' => round($skipDistanceKm, 1),
            'max_single_hop_km' => round($maxSingleHopKm, 1),
            'hops_to_clear_skip' => $hopsRequired,
        ]);
    }

    private function calculateHopDistance(float $heightKm, float $takeoffAngleDeg): float
    {
        $alpha = deg2rad($takeoffAngleDeg);
        $sinPhi = (self::EARTH_RADIUS_KM / (self::EARTH_RADIUS_KM + $heightKm)) * cos($alpha);
        $phi = asin($sinPhi);
        $theta = (M_PI / 2.0) - $alpha - $phi;

        return 2.0 * self::EARTH_RADIUS_KM * $theta;
    }

    /**
     * Calculates ionospheric parameters and per-band skip distances.
     */
    public function calculatePropagation(float $dxTakeoffAngleDeg = 10.0): array
    {
        $summary = $this->getHamPropagationSummary();

        $sfi = (float) ($summary['sfi']['flux'] ?? 70.0);
        $kp  = (float) ($summary['kp']['kp_index'] ?? $summary['kp']['estimated_kp'] ?? 2.0);

        // 1. Estimated Sunspot Number (SSN)
        $ssn = max(0.0, ($sfi - 63.7) / 0.728);

        // 2. Critical frequency foF2 (MHz) adjusted for geomagnetic Kp storming
        $stormPenalty = 1.0 - (0.06 * max(0.0, $kp - 2.0));
        $foF2 = max(1.5, (4.0 + 0.032 * max(0.0, $sfi - 60.0)) * $stormPenalty);

        // 3. Virtual F2 reflection height (km)
        $layerHeightKm = 250.0 + (0.4 * $sfi) + (12.0 * $kp);

        // 4. Maximum Usable Frequency for 3000 km path
        $muf3000 = $foF2 * self::M3000_FACTOR;

        // 5. Lowest Usable Frequency (approximate daytime D-layer absorption floor)
        $luf = max(1.8, (0.025 * $sfi) + (0.4 * $kp));

        // 6. Maximum single-hop ground distance at given DX takeoff angle
        $maxSingleHopKm = $this->calculateHopDistance($layerHeightKm, $dxTakeoffAngleDeg);

        // 7. Per-band skip distance and status
        $bands = [];
        foreach (self::BANDS_MHZ as $band => $freqMhz) {
            $bands[$band] = $this->evaluateBand($freqMhz, $foF2, $muf3000, $luf, $layerHeightKm, $maxSingleHopKm);
        }

        return [
            'inputs' => [
                'sfi' => $sfi,
                'kp' => $kp,
                'takeoff_angle_deg' => $dxTakeoffAngleDeg,
            ],
            'ionosphere' => [
                'estimated_ssn' => round($ssn, 1),
                'fof2_mhz' => round($foF2, 2),
                'muf_3000_mhz' => round($muf3000, 2),
                'luf_mhz' => round($luf, 2),
                'f2_height_km' => round($layerHeightKm, 1),
                'max_single_hop_km' => round($maxSingleHopKm, 1),
            ],
            'bands' => $bands,
        ];
    }

    private function evaluateBand(
        float $freqMhz,
        float $foF2,
        float $muf3000,
        float $luf,
        float $heightKm,
        float $maxSingleHopKm
    ): array {
        // Below foF2: vertical incidence works (NVIS, no skip zone)
        if ($freqMhz <= $foF2) {
            return [
                'frequency_mhz' => $freqMhz,
                'status' => $freqMhz < $luf ? 'high_absorption' : 'open_nvis',
                'skip_distance_km' => 0.0,
                'max_single_hop_km' => round($maxSingleHopKm, 1),
            ];
        }

        // Above MUF: signal escapes into space
        if ($freqMhz > $muf3000) {
            return [
                'frequency_mhz' => $freqMhz,
                'status' => 'closed_above_muf',
                'skip_distance_km' => null,
                'max_single_hop_km' => null,
            ];
        }

        // Secant Law critical incidence angle at the F2 layer
        $sinPhi = sqrt(1.0 - (($foF2 / $freqMhz) ** 2));
        $phiCrit = asin($sinPhi);

        // Minimum elevation angle that will still refract back to Earth
        $cosAlpha = ((self::EARTH_RADIUS_KM + $heightKm) / self::EARTH_RADIUS_KM) * $sinPhi;

        if ($cosAlpha >= 1.0) {
            return [
                'frequency_mhz' => $freqMhz,
                'status' => 'closed_escape',
                'skip_distance_km' => null,
                'max_single_hop_km' => null,
            ];
        }

        $alphaMin = acos($cosAlpha);
        $theta = (M_PI / 2.0) - $alphaMin - $phiCrit;
        $skipDistanceKm = max(0.0, 2.0 * self::EARTH_RADIUS_KM * $theta);

        return [
            'frequency_mhz' => $freqMhz,
            'status' => $freqMhz < $luf ? 'marginal_absorption' : 'open_dx',
            'skip_distance_km' => round($skipDistanceKm, 1),
            'max_single_hop_km' => round($maxSingleHopKm, 1),
        ];
    }

    #[AsCommand('propagation:warmup', description: 'Fetches fresh NOAA SWPC space weather data and warms the application cache')]
    public function warmup(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Warming NOAA SWPC Space Weather Cache');

        $results = $this->warmCache();
        $failures = 0;

        foreach ($results as $endpoint => $ok) {
            if ($ok) {
                $io->text(sprintf(' <info>✔</info> %s', $endpoint));
            } else {
                $io->text(sprintf(' <error>✘</error> %s (empty or failed)', $endpoint));
                $failures++;
            }
        }

        if ($failures > 0) {
            $io->warning(sprintf('%d endpoint(s) failed to warm. Check var/log/dev.log for details.', $failures));
            return Command::FAILURE;
        }

        $io->success('All space weather endpoints cached successfully for 1 hour.');

        return Command::SUCCESS;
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