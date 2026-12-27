<?php

namespace App\Service\Adif;

final class Exporter
{
    /**
     * Builds a valid ADIF (.adi) string from SQLite qsos rows.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    public function export(array $rows): string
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
}
