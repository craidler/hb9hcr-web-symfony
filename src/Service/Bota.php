<?php

namespace App\Service;

use Exception;
use App\Service\Adif;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Process\Process;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

class Bota implements ResetInterface
{
    private const CW_QSOS_COMPLETE = 25;
    private ?array $bunkerIndex = null;

    public function __construct(
        #[Target('wwbota.api.client')]
        private HttpClientInterface $wwbotaApiClient,
        #[Target('wwbota.auth.client')]
        private HttpClientInterface $wwbotaAuthClient,
        private SerializerInterface $serializer,
        private TagAwareCacheInterface $cache,
        private string $wwbotaUsername,
        private string $wwbotaPassword,
        private Connection $adifConnection,
        private Connection $botaConnection,
        private Adif $adif,
        private TagAwareCacheInterface $appTaggedCache,
    ) {}

    #[AsCommand('bota:render', description: 'Renders map screenshots for /bota and all operations via Playwright')]
    public function render(
        SymfonyStyle $io,
        #[Option(description: 'Base URL of the running application')]
        string $baseUrl = 'http://127.0.0.1:8000',
        #[Option(description: 'CSS selector to screenshot')]
        string $selector = '[data-screenshot]',
        #[Option(description: 'Number of parallel browser tabs')]
        int $concurrency = 4,
    ): int {
        $base = rtrim($baseUrl, '/');

        $urls = [$base . '/bota'];

        foreach ($this->getOperations() as $operation) {
            $urls[] = $base . '/bota/operation/' . $operation['slug'];
        }

        $io->progressStart(count($urls));

        $process = new Process([
            'docker',
            'exec',
            'playwright_runner',
            'python3',
            '/app/bin/bota-render.py',
            ...$urls,
            $selector,
            '--concurrency',
            (string) $concurrency,
        ]);
        $process->setTimeout(300);

        $process->run(function (string $type, string $buffer) use ($io): void {
            if ($type === Process::OUT) {
                $savedCount = substr_count($buffer, 'Saved:');
                if ($savedCount > 0) {
                    $io->progressAdvance($savedCount);
                }
            }
        });

        $io->progressFinish();

        if (!$process->isSuccessful()) {
            $io->error(trim($process->getErrorOutput() ?: $process->getOutput()));

            return Command::FAILURE;
        }

        $io->success(sprintf('Rendered screenshots for %d pages.', count($urls)));

        return Command::SUCCESS;
    }

    #[AsCommand('bota:warmup', description: 'Warms up the operations with QSOs added during the last hour')]
    public function warmup(SymfonyStyle $io): int
    {
        $this->adif->initSchema();

        $rows = $this->adifConnection->fetchAllAssociative(
            "SELECT my_sig, my_sig_info FROM qsos WHERE created_at >= datetime('now', '-1 hour')"
        );

        $references = [];

        foreach ($rows as $row) {
            // MY_SIG_INFO first, fallback to MY_SIG (same as uploadLogs())
            $raw = ($row['my_sig_info'] ?? '') !== '' ? $row['my_sig_info'] : ($row['my_sig'] ?? '');
            preg_match_all('#([A-Z0-9]+/[A-Z0-9]+-\d+)#i', (string) $raw, $matches);

            foreach ($matches[1] as $reference) {
                $references[strtoupper($reference)] = true;
            }
        }

        if ($references === []) {
            $io->success('No new references during the last hour.');

            return Command::SUCCESS;
        }

        $slugs = [];
        $unlisted = $references;

        foreach ($this->getOperations() as $operation) {
            foreach ($operation['location'] as $location) {
                foreach ($location[2] as $reference) {
                    if (isset($references[$reference])) {
                        $slugs[$operation['slug']] = true;
                        unset($unlisted[$reference]);
                    }
                }
            }
        }

        if ($unlisted !== []) {
            $io->note('Not part of any operation: ' . implode(', ', array_keys($unlisted)));
        }

        $slugs = array_keys($slugs);
        $failed = false;

        // Drops the operations and their logs, otherwise the stale entries would be reused
        $this->cache->invalidateTags($slugs);

        foreach ($slugs as $slug) {
            try {
                $this->getOperation($slug);
                $io->writeln('Warmed up ' . $slug);
            } catch (\Throwable $e) {
                $io->error($slug . ': ' . $e->getMessage());
                $failed = true;
            }
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
    
    /**
     * The latest activations (one per day and reference in MY_SIG), newest first.
     *
     * @return list<object{qso_date: string, reference: string, qsos: int, time_from: string, time_to: string}>
     */
    public function getActivations(int $limit = 5): array
    {
        $this->adif->initSchema();

        $rows = $this->adifConnection->createQueryBuilder()
            ->select('qso_date', 'time_on', 'qslmsg', 'my_sig_info')
            ->from('qsos')
            //->where("COALESCE(NULLIF(my_sig_info, ''), my_sig)")
            ->where("qslmsg GLOB '*[A-Z0-9]/[A-Z0-9]*-[0-9]*'")
            ->orderBy('qso_date', 'DESC')
            ->addOrderBy('time_on', 'DESC')
            ->executeQuery()
            ->iterateAssociative();

        $activations = [];
        $date = null;

        foreach ($rows as $row) {
            // Stop only between days, so the counts of the last day stay complete
            if ($row['qso_date'] !== $date && count($activations) >= $limit) {
                break;
            }
            $date = $row['qso_date'];

            preg_match_all('#([A-Z0-9]+/[A-Z0-9]+-\d+)#i', $row['qslmsg'], $matches);

            foreach (array_unique(array_map('strtoupper', $matches[1])) as $reference) {
                $activation = $activations[$date . ' ' . $reference] ??= (object) [
                    'qso_date' => $date,
                    'reference' => $reference,
                    'qsos' => 0,
                    'time_from' => $row['time_on'],
                    'time_to' => $row['time_on'],
                ];
                ++$activation->qsos;
                $activation->time_from = $row['time_on']; // rows run from late to early
            }
        }

        return array_slice(array_values($activations), 0, $limit);
    }

    public function getAwards(callable|null $filter = null): array
    {
        $awards = json_decode($this->cache->get('wwbota_api_awards', function (ItemInterface $item): string {
            $response = $this->wwbotaApiClient->request('GET', '/awards', [
                'auth_bearer' => $this->getToken(),
            ]);

            $item->tag(['awards']);
            $item->expiresAfter(86400);
            return $response->getContent();
        }));

        $awards = $filter ? array_filter($awards, $filter) : $awards;

        foreach ($awards as $award) {
            $award->name = str_replace($award->scheme . ' ', '', $award->name);
        }

        return $awards;
    }

    /**
     * Totals of the campaign and the unfinished locations with the fewest CW QSOs missing.
     *
     * @return array{
     *     operations: array{complete: int, total: int},
     *     locations: array{complete: int, total: int},
     *     objects: array{complete: int, inprogress: int, planned: int, total: int},
     *     targets: list<array{name: string, operation: string, slug: string, complete: int, total: int, cw_left: int}>
     * }
     */
    public function getCampaignProgress(int $targets = 5): array
    {
        $operations = ['complete' => 0, 'total' => 0];
        $locations = ['complete' => 0, 'total' => 0];
        $statuses = [];
        $unfinished = [];

        foreach ($this->getOperations() as $entry) {
            $operation = $this->getOperation($entry['slug']);
            $operationComplete = true;

            foreach ($operation->location as $location) {
                $complete = $cwLeft = 0;

                foreach ($location->objects as $object) {
                    $missing = max(0, self::CW_QSOS_COMPLETE - $object->modes->cw);
                    $cwLeft += $missing;
                    $complete += 0 === $missing ? 1 : 0;

                    $statuses[$object->reference] = match (true) {
                        0 === $missing => 'complete',
                        array_sum((array) $object->modes) > 0 => 'inprogress',
                        default => 'planned',
                    };
                }

                ++$locations['total'];

                if (0 === $cwLeft) {
                    ++$locations['complete'];
                    continue;
                }

                $operationComplete = false;
                $unfinished[] = [
                    'name' => $location->name,
                    'operation' => $entry['name'],
                    'slug' => $entry['slug'],
                    'complete' => $complete,
                    'total' => count($location->objects),
                    'cw_left' => $cwLeft,
                ];
            }

            ++$operations['total'];
            $operations['complete'] += $operationComplete ? 1 : 0;
        }

        usort($unfinished, static fn (array $a, array $b): int => [$a['cw_left'], $a['name']] <=> [$b['cw_left'], $b['name']]);

        $count = array_count_values($statuses);

        return [
            'operations' => $operations,
            'locations' => $locations,
            'objects' => [
                'complete' => $count['complete'] ?? 0,
                'inprogress' => $count['inprogress'] ?? 0,
                'planned' => $count['planned'] ?? 0,
                'total' => count($statuses),
            ],
            'targets' => array_slice($unfinished, 0, $targets),
        ];
    }

    public function getLogs(array $query = [], string|null $slug = null): array
    {
        $key = 'wwbota_api_log_' . base64_encode(json_encode($query));

        return json_decode(
            $this->cache->get($key, function (ItemInterface $item) use ($query, $slug): string {
                $response = $this->wwbotaApiClient->request('GET', '/logs/activator', [
                    'auth_bearer' => $this->getToken(),
                    'query' => $query,
                ]);

                $item->tag(['logs', $slug]);
                $item->expiresAfter(86400); 
                return $response->getContent();
            })
        );
    }

    public function getObject(string $reference): object
    {
        // Decode the bunker list only once, not once per lookup
        $this->bunkerIndex ??= array_column($this->getBunkers(), null, 'reference');

        // Cloned, because getOperation() adds properties to the object
        return isset($this->bunkerIndex[$reference])
            ? clone $this->bunkerIndex[$reference]
            : throw new Exception('Object ' . $reference . ' not found');
    }

    public function reset(): void
    {
        $this->bunkerIndex = null;
    }

    /**
     * All objects, each with a status: unplanned, planned, inprogress or complete.
     * QSO counts come from the cached operations.
     */
    public function getObjects(): array
    {
        $statuses = [];

        foreach ($this->getOperations() as $operation) {
            foreach ($this->getOperation($operation['slug'])->location as $location) {
                foreach ($location->objects as $object) {
                    $statuses[$object->reference] = match (true) {
                        $object->modes->cw >= self::CW_QSOS_COMPLETE => 'complete',
                        array_sum((array) $object->modes) > 0 => 'inprogress',
                        default => 'planned',
                    };
                }
            }
        }

        $objects = $this->getBunkers();

        foreach ($objects as $object) {
            $object->status = $statuses[$object->reference] ?? 'unplanned';
        }

        return $objects;
    }

    public function getBunker(string $reference): object
    {
        foreach ($this->getBunkers() as $bunker) {
            if ($bunker->reference == $reference) return $bunker;
        }

        throw new Exception("bunker $reference not found");
    }

    public function getBunkers(): array
    {
        return json_decode($this->cache->get('wwbota_api_bunkers', function (ItemInterface $item): string {
            $response = $this->wwbotaApiClient->request('GET', '/bunkers', [
                'auth_bearer' => $this->getToken(),
                'query' => [
                    'scheme' => 'HBBOTA',
                ],
            ]);

            $objects = json_decode($response->getContent());

            foreach ($objects as $object) {
                $object->lng = $object->long;
                unset($object->long);
            }

            $item->tag(['objects']);
            $item->expiresAfter(86400);
            return json_encode($objects);
        }));
    }

    public function getOperation(string $slug): object
    {
        return json_decode($this->cache->get('wwbota_api_operation_' . base64_encode($slug), function (ItemInterface $item) use ($slug): string {
            foreach ($this->getOperations() as $operation) {
                if ($operation['slug'] != $slug) continue;

                $operation['hunters'] = [];

                foreach ($operation['location'] as $i => $location) {
                    $completed = true;
                    $objects = [];

                    foreach ($location[2] as $object) {
                        $objects[] = $object = $this->getBunker($object);
                        $hunters = [];
                        $modes = ['cw' => 0, 'fm' => 0, 'ssb' => 0, 'ft8' => 0];
                        $last = null;

                        $logs = $this->getLogs([
                            'reference' => $object->reference,
                            'limit' => 100,
                        ], $slug);

                        foreach ($logs as $log) {
                            $hunters[] = $this->extractCallsign($log->hunter_call);                            
                            foreach ($log->modes as $mode) $modes[strtolower($mode)]++;
                            $last = $log->time > $last ? $log->time : $last;
                        }

                        $operation['hunters'] = array_merge($operation['hunters'], $hunters);
                        $object->hunters = array_unique($hunters);
                        $object->modes = (object)$modes;
                        sort($object->hunters);

                        $completed = 25 > $object->modes->cw ? false : $completed;
                    }

                    $operation['location'][$i] = $location = (object)[
                        'completed' => $completed,
                        'objects' => $objects,
                        'latlng' => $location[1],
                        'extras' => $location[3] ?? null,
                        'name' => $location[0],
                        'last' => $last,
                    ];
                }

                $operation['hunters'] = array_unique($operation['hunters']);
                sort($operation['hunters']);

                $item->tag(['operations', $slug]);
                $item->expiresAfter(86400);
                return json_encode($operation);
            }

            throw new Exception('Operation ' . $slug . ' not found');
        }));
    }

    public function getOperations(): array
    {
        $operations = require __DIR__ . '/../../config/contents/operations.php';

        usort($operations, function ($a, $b) {
            return strcmp($a['name'], $b['name']);
        });

        return $operations;
    }

    public function getSpots(callable|null $filter = null): array
    {
        $spots = json_decode($this->cache->get('wwbota_api_spots', function (ItemInterface $item): string {
            $response = $this->wwbotaApiClient->request('GET', '/spots', [
                'auth_bearer' => $this->getToken(),
            ]);

            $item->expiresAfter(300);
            return $response->getContent();
        }));

        return $filter ? array_filter($spots, $filter) : $spots;
    }

    public function uploadLogs(array $rows): int
    {
        $logs = [];        
        $uploaded = [];

        foreach ($rows as $row) {
            $extra = !empty($row['extra_tags'])
                ? json_decode((string) $row['extra_tags'], true, 512, JSON_THROW_ON_ERROR)
                : [];

            $stationCall = strtoupper($extra['STATION_CALLSIGN'] ?? $extra['OPERATOR'] ?? $this->wwbotaUsername);
            $timeRaw = str_pad((string) ($row['time_on'] ?? '000000'), 6, '0');
            $dateTime = \DateTimeImmutable::createFromFormat(
                'Y-m-d His',
                $row['qso_date'] . ' ' . $timeRaw,
                new \DateTimeZone('UTC')
            );

            if (!$dateTime) {
                continue;
            }

            $formattedTime = $dateTime->format('Y-m-d\TH:i:s\Z');
            $before = count($logs);

            // 1. Own activation references (check MY_SIG_INFO first, fallback to MY_SIG)
            $myRefsRaw = ($row['my_sig_info'] ?? '') !== '' ? $row['my_sig_info'] : ($row['my_sig'] ?? '');
            preg_match_all('#([A-Z0-9]+/[A-Z0-9]+-\d+)#i', (string) $myRefsRaw, $matches);

            foreach (array_unique($matches[1]) as $ref) {
                $logs[] = [
                    'activator_call' => $stationCall,
                    'hunter_call'    => strtoupper((string) $row['call']),
                    'reference'      => strtoupper($ref),
                    'time'           => $formattedTime,
                    'band'           => strtolower((string) $row['band']),
                    'mode'           => strtoupper((string) $row['mode']),
                    'rst_sent'       => $row['rst_sent'] ?? null,
                    'rst_rcvd'       => $row['rst_rcvd'] ?? null,
                ];
            }

            // 2. Bunker-to-Bunker (B2B) references from SIG_INFO in extra_tags
            if (!empty($extra['SIG_INFO'])) {
                preg_match_all('#([A-Z0-9]+/[A-Z0-9]+-\d+)#i', (string) $extra['SIG_INFO'], $b2bMatches);

                foreach (array_unique($b2bMatches[1]) as $ref) {
                    $logs[] = [
                        'activator_call' => strtoupper((string) $row['call']),
                        'hunter_call'    => $stationCall,
                        'reference'      => strtoupper($ref),
                        'time'           => $formattedTime,
                        'band'           => strtolower((string) $row['band']),
                        'mode'           => strtoupper((string) $row['mode']),
                        'rst_sent'       => $row['rst_rcvd'] ?? null,
                        'rst_rcvd'       => $row['rst_sent'] ?? null,
                    ];
                }
            }

            // Only QSOs which are part of the upload get marked afterwards
            if (count($logs) > $before) {
                $uploaded[] = (int) $row['id'];
            }
        }

        if ($logs === []) {
            return 0;
        }

        $response = $this->wwbotaApiClient->request('POST', '/logs', [
            'auth_bearer' => $this->getToken(),
            'json'        => $logs,
        ]);

        if (!in_array($response->getStatusCode(), [200, 201], true)) {
            throw new Exception('WWBOTA upload failed: ' . $response->getContent(false));
        }

        $this->adifConnection->executeStatement(
            "UPDATE qsos SET uploaded_at = datetime('now') WHERE id IN (:ids)",
            ['ids' => $uploaded],
            ['ids' => ArrayParameterType::INTEGER],
        );
        
        // The stats show the upload status
        $this->appTaggedCache->invalidateTags(['logbook']);

        return count($logs);
    }

    private function getToken(): string
    {
        return $this->cache->get('wwbota_api_token', function (ItemInterface $item): string {
            $response = $this->wwbotaAuthClient->request('POST', '/wp-json/wwbota/v1/token', [
                'json' => [
                    'username' => $this->wwbotaUsername,
                    'password' => $this->wwbotaPassword,
                ],
            ]);

            $data = $response->toArray();
            $expiresIn = $data['expires_in'] ?? 3600;
            $item->expiresAfter(max(60, $expiresIn - 300));
            return $data['token'];
        });
    }

    private function extractCallsign(string $callsign): string
    {
        return array_reduce(
            explode('/', $callsign),
            fn(?string $carry, string $item): string => mb_strlen($item) > mb_strlen($carry ?? '') ? $item : $carry,
            ''
        );
    }

    private function initSchema(): void
    {
        $this->botaConnection->executeStatement('PRAGMA journal_mode = WAL;');
        $this->botaConnection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS spots (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                call TEXT NOT NULL,
                time TEXT NOT NULL,
                freq REAL,
                mode TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE(call, time, freq, mode)
            );
        SQL);
    }
}