<?php

namespace App\Controller;

use App\Service\Bota;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class OperationController extends AbstractController
{   
    public function __construct(
        private Bota $bota
    ) {}

    #[Route('/operations', name: 'app_operations')]
    public function index(): Response
    {
        return $this->render('operation/index.html.twig', [
            'controller_name' => 'OperationController',
            'operations' => $this->bota->getOperations(),
            'objects' => $this->bota->getObjects(),
        ]);
    }

    #[Route('/operation/{name}', name: 'app_operation')]
    public function item(string $name): Response
    {
        return $this->render('operation/item.html.twig', [
            'controller_name' => 'OperationController',
            'name' => $name,
        ]);
    }
}
