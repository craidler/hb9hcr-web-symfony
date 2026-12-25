<?php

namespace App\Controller;

use App\Service\Bota;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ProjectController extends AbstractController
{
    #[Route('/projects', name: 'app_project_index')]
    public function index(): Response
    {
        return $this->render('project/index.html.twig', [
            'projects' => [
                ['slug' => 'codan-9360', 'title' => 'Codan 9360 Modification'],
                ['slug' => 'hb9hcr-keyer', 'title' => 'HB9HCR CW Keyer'],
                ['slug' => 'hb9hcr-key', 'title' => 'HB9HCR CW Key'],
                ['slug' => 'hb9hcr-tracker', 'title' => 'HB9HCR Tracker'],
            ],
        ]);
    }

    #[Route('/project/{slug}', name: 'app_project_item')]
    public function operation(string $slug): Response
    {
        return $this->render('project/' . $slug . '.html.twig', [
            'slug' => $slug,
        ]);
    }
}
