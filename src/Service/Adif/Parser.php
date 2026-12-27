<?php

namespace App\Service\Adif;

final class Parser
{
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
}
