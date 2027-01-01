<?php

namespace App\Controller;

use App\Service\Adif;
use App\Service\Bota;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\Encoder\CsvEncoder;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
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
        Adif $adif,
    ): Response
    {
        $spots = $bota->getSpots(function ($spot) {
            return 'live' == strtolower($spot->type) && 'hb9hcr' == strtolower($spot->call);
        });

        return $this->render('pages/about.html.twig', [
            'onair' => count($spots) ? array_shift($spots) : false,
            'qsos' => $adif->getLatestQsos(),
        ]);
    }

    #[Route('/bota', name: 'app_bota_index')]
    public function bota(
        Bota $bota,
    ): Response
    {
        return $this->render('pages/bota.html.twig', [
            'activations' => $bota->getActivations(),
            'operations' => $bota->getOperations(),
            'campaign' => $bota->getCampaignProgress(),
            'objects' => $bota->getObjects(),
            'awards' => $bota->getAwards(function ($award) {
                return 0 < $award->score && count($award->levels);
            }),
        ]);
    }

    #[Route('/bota/{event}-{year}', name: 'app_bota_event')]
    public function event(
        string $event, 
        int $year,
        Bota $bota,
    ): Response
    {
        $operation = $bota->getOperation('sperrstelle-urdorf');
        $objects = [];

        foreach ($operation->location as $location) {
            if (str_contains(strtolower($location->name), 'fadmatt')) $objects = array_merge($objects, $location->objects);
        }

        return $this->render("pages/bota/$event-$year.html.twig", [
            'objects' => $objects,
            'event' => $event,
            'year' => $year,
        ]);
    }

    #[Route('/bota/operation/{slug}', name: 'app_bota_operation')]
    public function operation(string $slug): Response
    {
        return $this->render('pages/operation.html.twig', [
            'operations' => $this->bota->getOperations(),
            'operation' => $this->bota->getOperation($slug),
            'slug' => $slug,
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
    
    #[Route('/projects', name: 'app_project_index')]
    public function projects(): Response
    {
        return $this->render('pages/projects.html.twig', [
            'projects' => include $this->getParameter('kernel.project_dir') . '/config/contents/projects.php',
        ]);
    }

    #[Route('/project/{slug}', name: 'app_project_item')]
    public function project(string $slug, SerializerInterface $serializer): Response
    {
        $projects = include $this->getParameter('kernel.project_dir') . '/config/contents/projects.php';
        $project = null;

        foreach ($projects as $p) {
            if ($p['slug'] == $slug) {
                $project = $p;
                break;
            }
        }

        $bom = @file_get_contents($this->getParameter('kernel.project_dir') . "/data/{$slug}.bom.csv");
        
        if ($bom) {
            $bom = str_starts_with($bom, "\xFF\xFE") ? mb_convert_encoding(substr($bom, 2), 'UTF-8', 'UTF-16LE') : $bom;
            $bom = preg_replace('/^\xEF\xBB\xBF/', '', $bom);
            $bom = preg_replace_callback('/^[^\r\n]+/', fn($m) => strtolower($m[0]), $bom);

            $bom = $serializer->decode($bom, CsvEncoder::FORMAT, [
                CsvEncoder::DELIMITER_KEY => "\t",
            ]);
        }

        return $this->render('projects/' . $slug . '/project.html.twig', [
            'content' => $project ? $project['content'] ?? [] : [],
            'slug' => $slug,
            'bom' => $bom,
        ]);
    }
}
