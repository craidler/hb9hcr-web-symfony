<?php

namespace App\Controller;

use App\Service\Bota;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class BotaController extends AbstractController
{
    public function __construct(
        private Bota $bota
    ) {}

    #[Route('/bota', name: 'app_bota_index')]
    public function index(): Response
    {
        return $this->render('bota/index.html.twig', [
            'operations' => $this->bota->getOperations(),
            'objects' => $this->bota->getObjects(),
        ]);
    }

    #[Route('/bota/operation/{slug}', name: 'app_bota_operation')]
    public function operation(string $slug): Response
    {
        return $this->render('bota/operation.html.twig', [
            'operation' => $this->bota->getOperation($slug),
        ]);
    }
}
