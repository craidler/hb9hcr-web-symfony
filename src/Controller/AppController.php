<?php

namespace App\Controller;

use App\Service\Adif\Importer;
use App\Service\Bota;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

final class AppController extends AbstractController
{
    public function __construct(
        private Bota $bota,
        private TagAwareCacheInterface $cache,
    ) {}

    #[Route('/', name: 'app_index')]
    public function index(
        Bota $bota,
        Connection $adifConnection,
        Importer $adifImporter,
    ): Response
    {
        $adifImporter->initSchema();

        $latestQsos = $adifConnection->createQueryBuilder()
            ->select('*')
            ->from('qsos')
            ->orderBy('qso_date', 'DESC')
            ->addOrderBy('time_on', 'DESC')
            ->setMaxResults(10)
            ->executeQuery()
            ->fetchAllAssociative();

        $spots = $bota->getSpots(function ($spot) {
            return 'live' == strtolower($spot->type) && 'hb9hcr' == strtolower($spot->call);
        });

        return $this->render('pages/about.html.twig', [
            'onair' => count($spots) ? array_shift($spots) : false,
            'qsos' => $latestQsos,
        ]);
    }

    #[Route('/bota', name: 'app_bota_index')]
    public function bota(
        Bota $bota,
    ): Response
    {
        return $this->render('pages/bota.html.twig', [
            'operations' => $bota->getOperations(),
            'objects' => $bota->getObjects(),
            'awards' => $bota->getAwards(function ($award) {
                return 0 < $award->score && count($award->levels);
            }),
        ]);
    }

    #[Route('/login', name: 'app_login')]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_index');
        }

        return $this->render('pages/login.html.twig', [
            'last_username' => $authenticationUtils->getLastUsername(),
            'error' => $authenticationUtils->getLastAuthenticationError(),
        ]);
    }

    #[Route('/logout', name: 'app_logout')]
    public function logout(): void
    {
        throw new \LogicException('This method is intercepted by the logout key on your firewall.');
    }

    #[Route('/bota/operation/{slug}', name: 'app_bota_operation')]
    public function operation(string $slug): Response
    {
        return $this->render('pages/operation.html.twig', [
            'operations' => $this->bota->getOperations(),
            'operation' => $this->bota->getOperation($slug),
        ]);
    }

    #[Route('/other', name: 'app_other')]
    public function other(): Response
    {
        return $this->render('pages/other.html.twig', [
        ]);
    }
    
    #[Route('/projects', name: 'app_project_index')]
    public function projects(): Response
    {
        return $this->render('pages/projects.html.twig', [
            'projects' => include __DIR__ . '/../../config/contents/projects.php',
        ]);
    }

    #[Route('/project/{slug}', name: 'app_project_item')]
    public function project(string $slug): Response
    {
        return $this->render('projects/' . $slug . '.html.twig', [
            'slug' => $slug,
        ]);
    }
}
