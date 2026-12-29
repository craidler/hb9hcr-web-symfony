<?php

namespace App\Service\Adif;

use App\Service\Adif\Parser;
use Doctrine\DBAL\Connection;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

final class Importer
{
    private const CORE_FIELDS = [
        'CALL', 'QSO_DATE', 'TIME_ON', 'BAND', 'FREQ',
        'MODE', 'RST_SENT', 'RST_RCVD', 'GRIDSQUARE', 'COUNTRY',
        'MY_SIG', 'MY_SIG_INFO', 'QSLMSG',
    ];

    public function __construct(
        private readonly Connection $adifConnection,
        private readonly Parser $adifParser,
        private readonly TagAwareCacheInterface $appTaggedCache,
    ) {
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
                    my_sig, my_sig_info, qslmsg, extra_tags
                ) VALUES (
                    :call, :qso_date, :time_on, :band, :freq, :mode,
                    :rst_sent, :rst_rcvd, :gridsquare, :country,
                    :my_sig, :my_sig_info, :qslmsg, :extra_tags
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
                    extra_tags = COALESCE(excluded.extra_tags, qsos.extra_tags)
            SQL);

            foreach ($this->adifParser->parse($content) as $record) {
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

    private function normalizeDate(string $adifDate): string
    {
        $digits = preg_replace('/\D/', '', $adifDate);
        if (strlen($digits) === 8) {
            return sprintf('%s-%s-%s', substr($digits, 0, 4), substr($digits, 4, 2), substr($digits, 6, 2));
        }

        return $adifDate;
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
                UNIQUE(call, qso_date, time_on, band, mode)
            );
        SQL);
        $this->adifConnection->executeStatement('CREATE INDEX IF NOT EXISTS idx_qsos_call ON qsos(call);');
        $this->adifConnection->executeStatement('CREATE INDEX IF NOT EXISTS idx_qsos_date ON qsos(qso_date);');
        $this->adifConnection->executeStatement('CREATE INDEX IF NOT EXISTS idx_qsos_my_sig ON qsos(my_sig, my_sig_info);');
    }
}
