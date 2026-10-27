<?php

declare(strict_types=1);

namespace App\Controller\V1;

use App\Service\ChatCompletionProxy;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class ChatCompletionsController
{
    public function __construct(private ChatCompletionProxy $proxy)
    {
    }

    #[Route('/v1/chat/completions', name: 'v1_chat_completions', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        try {
            $payload = json_decode($request->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->badRequest('Некорректный JSON в теле запроса');
        }

        if (!is_array($payload)) {
            return $this->badRequest('Тело запроса должно быть JSON-объектом');
        }

        $messages = $payload['messages'] ?? null;
        if (!is_array($messages) || $messages === []) {
            return $this->badRequest('Поле "messages" обязательно и должно быть непустым массивом');
        }

        $model = $payload['model'] ?? 'auto';
        if (!is_string($model) || $model === '') {
            return $this->badRequest('Поле "model" должно быть непустой строкой (или "auto")');
        }

        $stream = filter_var($payload['stream'] ?? $request->query->get('stream', false), \FILTER_VALIDATE_BOOL);

        return $this->proxy->handle($payload, $model, $stream);
    }

    private function badRequest(string $message): JsonResponse
    {
        return new JsonResponse([
            'error' => [
                'message' => $message,
                'type' => 'invalid_request_error',
                'code' => 'invalid_request',
            ],
        ], Response::HTTP_BAD_REQUEST);
    }
}
