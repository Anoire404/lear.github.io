<?php

namespace App\Controller;

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\PngWriter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Génère le QR code affiché sur la page d'accueil, qui pointe vers l'app
 * complète (même URL que sur PC) pour un accès depuis un téléphone sur le
 * même réseau WiFi.
 */
class MobileController extends AbstractController
{
    #[Route('/qr-code/mobile', name: 'app_mobile_qr', methods: ['GET'])]
    public function qrCode(): Response
    {
        $baseUrl = rtrim($_ENV['MOBILE_BASE_URL'] ?? 'http://127.0.0.1:8000', '/');
        $url     = $baseUrl . $this->generateUrl('app_home');

        $result = (new Builder(
            writer: new PngWriter(),
            data: $url,
            size: 260,
            margin: 10,
        ))->build();

        $response = new Response($result->getString());
        $response->headers->set('Content-Type', $result->getMimeType());

        return $response;
    }
}
