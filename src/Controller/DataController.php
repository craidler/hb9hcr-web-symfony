<?php
namespace App\Controller;

use App\Service\Adif;
use App\Service\Bota;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

#[IsGranted('IS_AUTHENTICATED')]
final class DataController  extends AbstractController
{
   #[Route('/data', name: 'app_data', methods: ['GET'])]
    public function data(
        Request $request,
        Bota $bota,
        Adif $adif,
    ): Response {
        $adif->initSchema();

        $filters = [
            'call'      => $request->query->getString('call'),
            'band'      => $request->query->getString('band'),
            'mode'      => $request->query->getString('mode'),
            'sig'       => $request->query->getString('sig'),
            'uploaded'  => $request->query->getString('uploaded'),
            'qso_date'  => $request->query->getString('qso_date'),
            'date_to'   => $request->query->getString('date_to'),
        ];

        $page = $request->query->getInt('page', 1);

        return $this->render('pages/data.html.twig', [
            'operations' => $bota->getOperations(),
            'stats'      => $adif->getSummary(),
            'logs'       => $adif->getQsos($filters, $page, 25),
            'filters'    => $filters,
        ]);
    }

    #[Route('/data/qso/{id}/uploaded-at', name: 'app_data_qso_uploaded_at', methods: ['POST'])]
    public function updateUploadedAt(
        int $id,
        Request $request,
        Adif $adif,
    ): Response {
        if (!$this->isCsrfTokenValid('qso_uploaded_' . $id, $request->request->getString('_token'))) {
            $this->addFlash('error', 'Invalid CSRF token.');
            return $this->redirectToRoute('app_data', $request->query->all(), Response::HTTP_SEE_OTHER);
        }

        $uploadedAt = $request->request->getString('uploaded_at');
        $adif->updateUploadedAt($id, $uploadedAt);
        $this->addFlash('success', sprintf('Updated uploaded_at for QSO #%d.', $id));

        return $this->redirectToRoute('app_data', $request->query->all(), Response::HTTP_SEE_OTHER);
    }

    #[Route('/data/cache', name: 'app_data_cache', methods: ['POST'])]
    public function cache(
        Request $request,
        TagAwareCacheInterface $cache,
    ): Response {
        $cache->invalidateTags([$request->getPayload()->getString('tag')]);

        return $this->redirectToRoute('app_data');
    }

    #[Route('/data/export', name: 'app_data_export', methods: ['GET'])]
    public function export(
        Request $request,
        Connection $adifConnection,
        Adif $adif,
    ): Response {
        $adif->initSchema();

        $period = $request->query->getString('period', 'day');
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        [$start, $end] = match ($period) {
            'day' => [
                $now->format('Y-m-d'),
                $now->format('Y-m-d'),
            ],
            'week' => [
                $now->modify('monday this week')->format('Y-m-d'),
                $now->modify('sunday this week')->format('Y-m-d'),
            ],
            'month' => [
                $now->modify('first day of this month')->format('Y-m-d'),
                $now->modify('last day of this month')->format('Y-m-d'),
            ],
            'year' => [
                $now->format('Y-01-01'),
                $now->format('Y-12-31'),
            ],
            'all' => [null, null],
            default => throw $this->createNotFoundException('Invalid export period.'),
        };

        $qb = $adifConnection->createQueryBuilder()
            ->select('*')
            ->from('qsos')
            ->orderBy('qso_date', 'ASC')
            ->addOrderBy('time_on', 'ASC');

        if ($start !== null && $end !== null) {
            $qb->where('qso_date >= :start')
               ->andWhere('qso_date <= :end')
               ->setParameter('start', $start)
               ->setParameter('end', $end);
        }

        $rows = $qb->executeQuery()->fetchAllAssociative();
        $adifContent = $adif->export($rows);
        $filename = sprintf('logbook_%s_%s.adi', $period, $now->format('Ymd'));

        $response = new Response($adifContent);
        $response->headers->set('Content-Type', 'application/octet-stream');
        $response->headers->set(
            'Content-Disposition',
            HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename)
        );

        return $response;
    }

    #[Route('/data/import', name: 'app_data_import', methods: ['POST'])]
    public function import(
        Request $request, 
        Adif $adif,
    ): Response {
        if (!$this->isCsrfTokenValid('adif_import', $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'Invalid CSRF token.');
            return $this->redirectToRoute('app_data', [], Response::HTTP_SEE_OTHER);
        }

        /** @var UploadedFile|null $file */
        $file = $request->files->get('adif_file');

        if (!$file instanceof UploadedFile || !$file->isValid()) {
            $this->addFlash('error', 'Please select a valid ADIF (.adi / .adif) file.');
            return $this->redirectToRoute('app_data', [], Response::HTTP_SEE_OTHER);
        }

        $ext = strtolower($file->getClientOriginalExtension());
        if (!in_array($ext, ['adi', 'adif', 'txt'], true)) {
            $this->addFlash('error', 'Only .adi or .adif files are allowed.');
            return $this->redirectToRoute('app_data', [], Response::HTTP_SEE_OTHER);
        }

        try {
            $count = $adif->importFile($file->getPathname());
            $this->addFlash('success', sprintf('Processed %d QSO from: "%s".', $count, $file->getClientOriginalName()));
        } catch (\Throwable $e) {
            $this->addFlash('error', sprintf('Import failed: %s', $e->getMessage()));
        }

        return $this->redirectToRoute('app_data', [], Response::HTTP_SEE_OTHER);
    }
    
    #[Route('/data/upload', name: 'app_data_upload', methods: ['POST'])]
    public function upload(
        Request $request,
        Connection $adifConnection,
        Adif $adif,
        Bota $bota,
    ): Response {
        if (!$this->isCsrfTokenValid('bota_upload', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $period = $request->request->get('period', 'day');
        $targetDate = match ($period) {
            'yesterday' => (new \DateTimeImmutable('yesterday', new \DateTimeZone('UTC')))->format('Y-m-d'),
            default     => (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->format('Y-m-d'),
        };

        $adif->initSchema();

        $rows = $adifConnection->fetchAllAssociative(
            'SELECT * FROM qsos WHERE qso_date = :date AND uploaded_at IS NULL AND (my_sig_info IS NOT NULL OR my_sig IS NOT NULL) ORDER BY time_on ASC',
            ['date' => $targetDate]
        );

        if ($rows === []) {
            $this->addFlash('warning', sprintf('No new BOTA QSOs found for %s.', $targetDate));
            return $this->redirectToRoute('app_data');
        }

        try {
            $count = $bota->uploadLogs($rows);
            $this->addFlash('success', sprintf('Uploaded %d log entries for %s.', $count, $targetDate));
        } catch (\Throwable $e) {
            $this->addFlash('danger', 'Upload error: ' . $e->getMessage());
        }

        return $this->redirectToRoute('app_data');
    }
}