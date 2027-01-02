<?php

namespace App\Service;

use App\Service\Adif\Parser;
use Doctrine\DBAL\Connection;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

class Adif 
{
    private const CORE_FIELDS = [
        'CALL', 'QSO_DATE', 'TIME_ON', 'BAND', 'FREQ',
        'MODE', 'RST_SENT', 'RST_RCVD', 'GRIDSQUARE', 'COUNTRY',
        'MY_SIG', 'MY_SIG_INFO', 'QSLMSG',
    ];

    public function __construct(
        private readonly Connection $adifConnection,
        private readonly TagAwareCacheInterface $appTaggedCache,
    ) {
    }

    public function getLatestQsos(int $maxResults = 10): array
    {
        $this->initSchema();

        return $this->adifConnection->createQueryBuilder()
            ->select('*')
            ->from('qsos')
            ->orderBy('qso_date', 'DESC')
            ->addOrderBy('time_on', 'DESC')
            ->setMaxResults($maxResults)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * @param array{
     *     call?: string,
     *     band?: string,
     *     mode?: string,
     *     sig?: string,
     *     uploaded?: string,
     *     date_from?: string,
     *     date_to?: string,
     * } $filters
     *
     * @return array{
     *     items: list<array<string, mixed>>,
     *     total: int,
     *     page: int,
     *     limit: int,
     *     pages: int,
     * }
     */
    public function getQsos(array $filters = [], int $page = 1, int $limit = 25): array
    {
        $this->initSchema();

        $page = max(1, $page);
        $limit = max(1, min(200, $limit));
        $offset = ($page - 1) * $limit;

        $qb = $this->adifConnection->createQueryBuilder()
            ->from('qsos');

        if (!empty($filters['call'])) {
            $qb->andWhere('call LIKE :call')
            ->setParameter('call', '%' . strtoupper(trim($filters['call'])) . '%');
        }

        if (!empty($filters['band'])) {
            $qb->andWhere('band = :band')
            ->setParameter('band', strtolower(trim($filters['band'])));
        }

        if (!empty($filters['mode'])) {
            $qb->andWhere('mode = :mode')
            ->setParameter('mode', strtoupper(trim($filters['mode'])));
        }

        if (!empty($filters['sig'])) {
            $qb->andWhere('(my_sig_info LIKE :sig OR my_sig LIKE :sig)')
            ->setParameter('sig', '%' . strtoupper(trim($filters['sig'])) . '%');
        }

        if (!empty($filters['qso_date'])) {
            $qb->andWhere('qso_date = :qso_date')
            ->setParameter('qso_date', $filters['qso_date']);
        }

        if (!empty($filters['date_from'])) {
            $qb->andWhere('qso_date >= :date_from')
            ->setParameter('date_from', $filters['date_from']);
        }

        if (!empty($filters['date_to'])) {
            $qb->andWhere('qso_date <= :date_to')
            ->setParameter('date_to', $filters['date_to']);
        }

        match ($filters['uploaded'] ?? '') {
            'yes' => $qb->andWhere('uploaded_at IS NOT NULL'),
            'no'  => $qb->andWhere('uploaded_at IS NULL'),
            default => null,
        };

        $total = (int)(clone $qb)->select('COUNT(*)')->executeQuery()->fetchOne();
        $items = $qb->select('*')
            ->orderBy('qso_date', 'DESC')
            ->addOrderBy('time_on', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();

        return [
            'items' => $items,
            'total' => $total,
            'page'  => $page,
            'limit' => $limit,
            'pages' => max(1, (int) ceil($total / $limit)),
        ];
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
                    MAX(qso_date) AS last_qso_date,
                    COUNT(*) FILTER (WHERE is_bota) AS bota_qsos,
                    COUNT(*) FILTER (WHERE is_bota AND uploaded_at IS NOT NULL) AS uploaded_qsos
                FROM (
                    -- Same selection as the upload: only these QSOs can ever be sent
                    SELECT *,
                        (my_sig_info IS NOT NULL OR my_sig IS NOT NULL) AND (
                            UPPER(COALESCE(NULLIF(my_sig_info, ''), my_sig, '')) GLOB '*[A-Z0-9]/[A-Z0-9]*-[0-9]*'
                            OR UPPER(COALESCE(json_extract(extra_tags, '$.SIG_INFO'), '')) GLOB '*[A-Z0-9]/[A-Z0-9]*-[0-9]*'
                        ) AS is_bota
                    FROM qsos
                )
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

    /**
     * Builds a valid ADIF (.adi) string from SQLite qsos rows.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    public function exportFile(array $rows): string
    {
        $out = [
            sprintf('ADIF Export generated on %s UTC', gmdate('Y-m-d H:i:s')),
            $this->formatTag('ADIF_VER', '3.1.5'),
            $this->formatTag('PROGRAMID', 'Symfony ADIF Logbook'),
            '<EOH>',
            '',
        ];

        foreach ($rows as $row) {
            $tags = [];

            $coreMap = [
                'CALL' => $row['call'] ?? null,
                'QSO_DATE' => isset($row['qso_date']) ? str_replace('-', '', (string) $row['qso_date']) : null,
                'TIME_ON' => $row['time_on'] ?? null,
                'BAND' => $row['band'] ?? null,
                'FREQ' => isset($row['freq']) && $row['freq'] !== null ? sprintf('%.6f', (float) $row['freq']) : null,
                'MODE' => $row['mode'] ?? null,
                'RST_SENT' => $row['rst_sent'] ?? null,
                'RST_RCVD' => $row['rst_rcvd'] ?? null,
                'GRIDSQUARE' => $row['gridsquare'] ?? null,
                'COUNTRY' => $row['country'] ?? null,
                'MY_SIG' => $row['my_sig'] ?? null,
                'MY_SIG_INFO' => $row['my_sig_info'] ?? null,
                'QSLMSG' => $row['qslmsg'] ?? null,
            ];

            foreach ($coreMap as $name => $value) {
                if ($value !== null && $value !== '') {
                    $tags[] = $this->formatTag($name, (string) $value);
                }
            }

            // Append remaining tags stored in extra_tags JSON
            if (!empty($row['extra_tags'])) {
                $extra = json_decode((string) $row['extra_tags'], true, 512, JSON_THROW_ON_ERROR);
                if (is_array($extra)) {
                    foreach ($extra as $name => $value) {
                        if ($value !== null && $value !== '') {
                            $tags[] = $this->formatTag(strtoupper((string) $name), (string) $value);
                        }
                    }
                }
            }

            $tags[] = '<EOR>';
            $out[] = implode(' ', $tags);
        }

        return implode("\r\n", $out) . "\r\n";
    }

    public function importFile(string $filePath): int
    {
        $this->initSchema();

        $content = file_get_contents($filePath);
        if ($content === false) {
            throw new \RuntimeException(sprintf('Could not read ADIF file: %s', $filePath));
        }

        $imported = 0;

        $this->adifConnection->transactional(function (Connection $conn) use ($content, &$imported): void {
            $stmt = $conn->prepare(<<<'SQL'
                INSERT INTO qsos (
                    call, qso_date, time_on, band, freq, mode,
                    rst_sent, rst_rcvd, gridsquare, country,
                    my_sig, my_sig_info, qslmsg, extra_tags, created_at
                ) VALUES (
                    :call, :qso_date, :time_on, :band, :freq, :mode,
                    :rst_sent, :rst_rcvd, :gridsquare, :country,
                    :my_sig, :my_sig_info, :qslmsg, :extra_tags, datetime('now')
                )
                ON CONFLICT(call, qso_date, time_on, band, mode) DO UPDATE SET
                    freq = COALESCE(excluded.freq, qsos.freq),
                    rst_sent = COALESCE(excluded.rst_sent, qsos.rst_sent),
                    rst_rcvd = COALESCE(excluded.rst_rcvd, qsos.rst_rcvd),
                    gridsquare = COALESCE(excluded.gridsquare, qsos.gridsquare),
                    country = COALESCE(excluded.country, qsos.country),
                    my_sig = COALESCE(excluded.my_sig, qsos.my_sig),
                    my_sig_info = COALESCE(excluded.my_sig_info, qsos.my_sig_info),
                    qslmsg = COALESCE(excluded.qslmsg, qsos.qslmsg),
                    extra_tags = COALESCE(excluded.extra_tags, qsos.extra_tags),
                    -- Changed references have to be uploaded again
                    uploaded_at = CASE
                        WHEN COALESCE(excluded.my_sig, qsos.my_sig) IS qsos.my_sig
                            AND COALESCE(excluded.my_sig_info, qsos.my_sig_info) IS qsos.my_sig_info
                            AND json_extract(COALESCE(excluded.extra_tags, qsos.extra_tags), '$.SIG_INFO')
                                IS json_extract(qsos.extra_tags, '$.SIG_INFO')
                        THEN qsos.uploaded_at
                    END
            SQL);

            foreach ($this->parse($content) as $record) {
                if (empty($record['CALL']) || empty($record['QSO_DATE']) || empty($record['TIME_ON'])) {
                    continue;
                }

                // Decode HTML entities (e.g. &#353; -> š in NAME/QTH) across remaining fields
                $extra = array_map(
                    static fn (string $v): string => html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    array_diff_key($record, array_flip(self::CORE_FIELDS))
                );

                $stmt->bindValue('call', strtoupper($record['CALL']));
                $stmt->bindValue('qso_date', $this->normalizeDate($record['QSO_DATE']));
                $stmt->bindValue('time_on', substr(preg_replace('/\D/', '', $record['TIME_ON']), 0, 6));
                $stmt->bindValue('band', isset($record['BAND']) ? strtolower($record['BAND']) : null);
                $stmt->bindValue('freq', isset($record['FREQ']) ? (float) $record['FREQ'] : null);
                $stmt->bindValue('mode', isset($record['MODE']) ? strtoupper($record['MODE']) : null);
                $stmt->bindValue('rst_sent', $record['RST_SENT'] ?? null);
                $stmt->bindValue('rst_rcvd', $record['RST_RCVD'] ?? null);
                $stmt->bindValue('gridsquare', isset($record['GRIDSQUARE']) ? strtoupper($record['GRIDSQUARE']) : null);
                $stmt->bindValue('country', $record['COUNTRY'] ?? null);
                $stmt->bindValue('my_sig', isset($record['MY_SIG']) ? strtoupper($record['MY_SIG']) : null);
                $stmt->bindValue('my_sig_info', isset($record['MY_SIG_INFO']) ? strtoupper($record['MY_SIG_INFO']) : null);
                $stmt->bindValue('qslmsg', $record['QSLMSG'] ?? null);
                $stmt->bindValue('extra_tags', $extra !== [] ? json_encode($extra, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null);

                $imported += (int) $stmt->executeStatement();
            }
        });

        $this->appTaggedCache->invalidateTags(['logbook']);

        return $imported;
    }

    public function initSchema(): void
    {
        $this->adifConnection->executeStatement('PRAGMA journal_mode = WAL;');
        $this->adifConnection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS qsos (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                call TEXT NOT NULL,
                qso_date TEXT NOT NULL,
                time_on TEXT NOT NULL,
                band TEXT,
                freq REAL,
                mode TEXT,
                rst_sent TEXT,
                rst_rcvd TEXT,
                gridsquare TEXT,
                country TEXT,
                my_sig TEXT,
                my_sig_info TEXT,
                qslmsg TEXT,
                extra_tags TEXT,
                created_at TEXT,
                uploaded_at TEXT,
                UNIQUE(call, qso_date, time_on, band, mode)
            );
        SQL);

        // Databases created before these columns existed are upgraded in place
        $columns = $this->adifConnection->fetchFirstColumn("SELECT name FROM pragma_table_info('qsos')");

        foreach (['created_at', 'uploaded_at'] as $column) {
            if (!in_array($column, $columns, true)) {
                $this->adifConnection->executeStatement(sprintf('ALTER TABLE qsos ADD COLUMN %s TEXT', $column));
            }
        }

        $this->adifConnection->executeStatement('CREATE INDEX IF NOT EXISTS idx_qsos_call ON qsos(call);');
        $this->adifConnection->executeStatement('CREATE INDEX IF NOT EXISTS idx_qsos_date ON qsos(qso_date);');
        $this->adifConnection->executeStatement('CREATE INDEX IF NOT EXISTS idx_qsos_my_sig ON qsos(my_sig, my_sig_info);');
    }

     /**
     * Parses an ADIF (.adi) string and yields associative arrays of uppercased tags.
     *
     * @return \Generator<int, array<string, string>>
     */
    public function parse(string $content): \Generator
    {
        // Strip everything up to and including <EOH> (End of Header), if present
        if (preg_match('/<eoh>/i', $content, $match, PREG_OFFSET_CAPTURE)) {
            $offset = $match[0][1] + strlen($match[0][0]);
        } else {
            $offset = 0;
        }

        $length = strlen($content);
        $record = [];

        while ($offset < $length) {
            // Find the next opening tag '<'
            $tagStart = strpos($content, '<', $offset);
            if ($tagStart === false) {
                break;
            }

            $tagEnd = strpos($content, '>', $tagStart);
            if ($tagEnd === false) {
                break;
            }

            $tagContent = substr($content, $tagStart + 1, $tagEnd - $tagStart - 1);
            $offset = $tagEnd + 1;

            // Check for End of Record (<EOR>)
            if (strcasecmp(trim($tagContent), 'eor') === 0) {
                if ($record !== []) {
                    yield $record;
                    $record = [];
                }
                continue;
            }

            // Parse <FIELD_NAME:LENGTH[:DATA_TYPE]>
            $parts = explode(':', $tagContent);
            if (count($parts) < 2) {
                continue;
            }

            $fieldName = strtoupper(trim($parts[0]));
            $dataLength = (int) $parts[1];

            if ($dataLength > 0) {
                $value = substr($content, $offset, $dataLength);
                $record[$fieldName] = trim($value);
                $offset += $dataLength;
            }
        }

        // Yield trailing record if file lacked a final <EOR>
        if ($record !== []) {
            yield $record;
        }
    }

    private function formatTag(string $name, string $value): string
    {
        // Encode non-ASCII characters as numeric HTML entities so strlen() matches ADIF byte length
        $encoded = preg_replace_callback(
            '/[^\x20-\x7E]/u',
            static fn (array $m): string => '&#' . mb_ord($m[0], 'UTF-8') . ';',
            $value
        ) ?? $value;

        return sprintf('<%s:%d>%s', $name, strlen($encoded), $encoded);
    }

    private function normalizeDate(string $adifDate): string
    {
        $digits = preg_replace('/\D/', '', $adifDate);
        if (strlen($digits) === 8) {
            return sprintf('%s-%s-%s', substr($digits, 0, 4), substr($digits, 4, 2), substr($digits, 6, 2));
        }

        return $adifDate;
    }

    public function updateUploadedAt(int $id, ?string $uploadedAt): void
    {
        $this->initSchema();

        $value = ($uploadedAt !== null && trim($uploadedAt) !== '') ? trim($uploadedAt) : null;

        $this->adifConnection->update('qsos', ['uploaded_at' => $value], ['id' => $id]);
        $this->appTaggedCache->invalidateTags(['logbook']);
    }
}