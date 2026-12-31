<?php

namespace App\Service;

class PropagationCalculator
{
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

    public function __construct(
        private readonly SpaceWeather $spaceWeather,
    ) {}

    /**
     * Calculates ionospheric parameters and per-band skip distances.
     */
    public function calculatePropagation(float $dxTakeoffAngleDeg = 10.0): array
    {
        $summary = $this->spaceWeather->getHamPropagationSummary();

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

    private function calculateHopDistance(float $heightKm, float $takeoffAngleDeg): float
    {
        $alpha = deg2rad($takeoffAngleDeg);
        $sinPhi = (self::EARTH_RADIUS_KM / (self::EARTH_RADIUS_KM + $heightKm)) * cos($alpha);
        $phi = asin($sinPhi);
        $theta = (M_PI / 2.0) - $alpha - $phi;

        return 2.0 * self::EARTH_RADIUS_KM * $theta;
    }
}
