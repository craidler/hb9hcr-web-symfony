<?php

namespace App\Controller;

use App\Service\Bota;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class OperatorController extends AbstractController
{
    public function __construct(
        private Bota $bota
    ) {}

    #[Route('/', name: 'app_index')]
    public function index(): Response
    {
        $spots = $this->bota->getSpots(function ($spot) {
            return 'live' == strtolower($spot->type) && 'hb9hcr' == strtolower($spot->call);
        });

        return $this->render('operator/index.html.twig', [
            'onair' => count($spots) ? array_shift($spots) : false,
        ]);
    }
}
