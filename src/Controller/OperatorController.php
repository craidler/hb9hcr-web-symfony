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
        return $this->render('operator/index.html.twig', [
            'controller_name' => 'IndexController',
            'token' => $this->bota->getToken(),
            'logs' => $this->bota->getLogs([
                'limit' => 10,
            ]),
        ]);
    }
}
