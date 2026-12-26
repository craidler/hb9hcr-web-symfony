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
            'awards' => $this->bota->getAwards(function ($award) {
                return 0 < $award->score && count($award->levels);
            }),
        ]);
    }

    #[Route('/bota/operation/{slug}', name: 'app_bota_operation')]
    public function operation(string $slug): Response
    {
        return $this->render('bota/operation.html.twig', [
            'operations' => $this->bota->getOperations(),
            'operation' => $this->bota->getOperation($slug),
        ]);
    }
}
