<?php

namespace App\Controller;

use App\Repository\ImportSessionRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * HomeController - Page d'accueil avec historique des sessions
 */
class HomeController extends AbstractController
{
    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function index(ImportSessionRepository $repo): Response
    {
        $sessions = $repo->findRecentWithFiles(10);

        return $this->render('home/index.html.twig', [
            'sessions' => $sessions,
        ]);
    }
}
