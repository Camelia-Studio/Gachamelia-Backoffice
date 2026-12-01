<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Guide public : une page pour les administrateurs de serveur, une pour les membres.
 */
#[Route('/guide')]
final class GuideController extends AbstractController
{
    /** Pages du guide, dans l'ordre du sitemap. */
    public const array ROUTES = ['app_guide', 'app_guide_admin', 'app_guide_members'];

    #[Route('', name: 'app_guide', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('guide/index.html.twig');
    }

    #[Route('/administrateur', name: 'app_guide_admin', methods: ['GET'])]
    public function admin(): Response
    {
        return $this->render('guide/admin.html.twig');
    }

    #[Route('/membres', name: 'app_guide_members', methods: ['GET'])]
    public function members(): Response
    {
        return $this->render('guide/members.html.twig');
    }
}
