<?php

namespace App\Controller;

use App\Service\Adif\Importer;
use App\Service\SpaceWeather;
use App\Service\Codan9350PropagationCalculator;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class OtherController extends AbstractController
{
    private const PER_PAGE = 10;

    #[Route('/other', name: 'app_other', methods: ['GET'])]
    public function index(Request $request, Connection $adifConnection, Importer $adifImporter, SpaceWeather $spaceWeather, Codan9350PropagationCalculator $codanCalculator): Response
    {
        $adifImporter->initSchema();

        $filters = [
            'call' => trim((string) $request->query->get('call', '')),
            'band' => trim((string) $request->query->get('band', '')),
            'mode' => trim((string) $request->query->get('mode', '')),
            'ref' => trim((string) $request->query->get('ref', '')),
            'date_from' => trim((string) $request->query->get('date_from', '')),
            'date_to' => trim((string) $request->query->get('date_to', '')),
        ];

        $page = max(1, $request->query->getInt('page', 1));
        $offset = ($page - 1) * self::PER_PAGE;

        $qb = $adifConnection->createQueryBuilder()->from('qsos');

        if ($filters['call'] !== '') {
            $qb->andWhere('call LIKE :call')
               ->setParameter('call', '%' . strtoupper($filters['call']) . '%');
        }

        if ($filters['band'] !== '') {
            $qb->andWhere('band = :band')
               ->setParameter('band', strtolower($filters['band']));
        }

        if ($filters['mode'] !== '') {
            $qb->andWhere('mode = :mode')
               ->setParameter('mode', strtoupper($filters['mode']));
        }

        // Matches primary MY_SIG_INFO or multi-bunker references in QSLMSG (e.g. "B/HB-2492")
        if ($filters['ref'] !== '') {
            $qb->andWhere('(my_sig_info LIKE :ref OR qslmsg LIKE :ref)')
               ->setParameter('ref', '%' . strtoupper($filters['ref']) . '%');
        }

        if ($filters['date_from'] !== '') {
            $qb->andWhere('qso_date >= :date_from')
               ->setParameter('date_from', $filters['date_from']);
        }

        if ($filters['date_to'] !== '') {
            $qb->andWhere('qso_date <= :date_to')
               ->setParameter('date_to', $filters['date_to']);
        }

        // Total matching count for pagination
        $countQb = clone $qb;
        $total = (int) $countQb->select('COUNT(*)')->executeQuery()->fetchOne();

        // Fetch paginated QSOs (newest first)
        $rows = $qb
            ->select('id, call, qso_date, time_on, band, freq, mode, rst_sent, rst_rcvd, gridsquare, my_sig, my_sig_info, qslmsg, extra_tags')
            ->orderBy('qso_date', 'DESC')
            ->addOrderBy('time_on', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults(self::PER_PAGE)
            ->executeQuery()
            ->fetchAllAssociative();

        // Decode extra_tags JSON so Twig can access NAME, QTH, SIG_INFO, etc. directly
        $qsos = array_map(static function (array $row): array {
            $row['extra'] = $row['extra_tags'] !== null
                ? json_decode($row['extra_tags'], true, 512, JSON_THROW_ON_ERROR)
                : [];
            return $row;
        }, $rows);

        // Distinct bands & modes for filter dropdowns
        $bands = $adifConnection->fetchFirstColumn('SELECT DISTINCT band FROM qsos WHERE band IS NOT NULL ORDER BY band');
        $modes = $adifConnection->fetchFirstColumn('SELECT DISTINCT mode FROM qsos WHERE mode IS NOT NULL ORDER BY mode');

        return $this->render('pages/other.html.twig', [
            'spaceweather' => $spaceWeather->getHamPropagationSummary(),
            'codan' => $codanCalculator->calculateMobilePropagation(
                txWatts: 100.0,
                takeoffAngleDeg: 20.0,
                hasNvisKit: false
            ),
            'qsos' => $qsos,
            'filters' => $filters,
            'bands' => $bands,
            'modes' => $modes,
            'total' => $total,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
        ]);
    }
}
