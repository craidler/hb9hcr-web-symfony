<?php

namespace App\Service;

class Codan9350PropagationCalculator
{
    private const EARTH_RADIUS_KM = 6371.0;
    private const M3000_FACTOR = 3.0;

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
        private readonly SpaceWeather $spaceWeather,
    ) {}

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
        $summary = $this->spaceWeather->getHamPropagationSummary();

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
                'model' => 'Codan 9350 (2.47m Vertical)',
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
}
