<?php

namespace App\Controller;

use App\Service\ChatbotService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class ChatController extends AbstractController
{
    #[Route('/api/chat', name: 'app_chat_ask', methods: ['POST'])]
    public function ask(Request $request, ChatbotService $chatbot): JsonResponse
    {
        $data     = json_decode($request->getContent(), true) ?? [];
        $question = trim((string)($data['message'] ?? ''));

        if ($question === '') {
            return $this->json(['reply' => 'Posez-moi une question.', 'action' => null]);
        }

        return $this->json($chatbot->ask($question));
    }
}
