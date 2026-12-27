<?php

namespace App\Service\Adif;

use Doctrine\DBAL\Connection;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

final class Stats
{
    public function __construct(
        private readonly Connection $adifConnection,
        private readonly TagAwareCacheInterface $appTaggedCache,
    ) {
    }

    /**
     * @return array{
     *     totals: array<string, int|string|null>,
     *     by_band: list<array{band: string, count: int}>,
     *     by_mode: list<array{mode: string, count: int}>,
     *     top_activations: list<array{my_sig: string, my_sig_info: string, count: int}>
     * }
     */
    public function getSummary(): array
    {
        return $this->appTaggedCache->get('logbook_stats_summary', function (ItemInterface $item): array {
            $item->tag(['logbook']);
            $item->expiresAfter(3600);

            $totals = $this->adifConnection->fetchAssociative(<<<'SQL'
                SELECT
                    COUNT(*) AS total_qsos,
                    COUNT(DISTINCT call) AS unique_calls,
                    COUNT(DISTINCT json_extract(extra_tags, '$.DXCC')) AS dxcc_entities,
                    COUNT(DISTINCT SUBSTR(gridsquare, 1, 4)) AS unique_grids,
                    COUNT(DISTINCT my_sig_info) AS activations,
                    MIN(qso_date) AS first_qso_date,
                    MAX(qso_date) AS last_qso_date
                FROM qsos
            SQL) ?: [];

            $byBand = $this->adifConnection->fetchAllAssociative(<<<'SQL'
                SELECT COALESCE(band, 'unknown') AS band, COUNT(*) AS count
                FROM qsos
                GROUP BY band
                ORDER BY count DESC
            SQL);

            $byMode = $this->adifConnection->fetchAllAssociative(<<<'SQL'
                SELECT COALESCE(mode, 'unknown') AS mode, COUNT(*) AS count
                FROM qsos
                GROUP BY mode
                ORDER BY count DESC
            SQL);

            $topActivations = $this->adifConnection->fetchAllAssociative(<<<'SQL'
                SELECT my_sig, my_sig_info, COUNT(*) AS count
                FROM qsos
                WHERE my_sig_info IS NOT NULL AND my_sig_info != ''
                GROUP BY my_sig, my_sig_info
                ORDER BY count DESC
                LIMIT 10
            SQL);

            return [
                'totals' => $totals,
                'by_band' => $byBand,
                'by_mode' => $byMode,
                'top_activations' => $topActivations,
            ];
        });
    }
}
