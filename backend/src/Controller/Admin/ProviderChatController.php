<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Provider;
use App\Repository\ProviderRepository;
use App\Service\ProviderChatProxy;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Чат-плейграунд админки: запрос уходит выбранному провайдеру напрямую,
 * без роутинга по пулу. История сообщений на бэкенде не сохраняется.
 */
#[Route('/admin')]
class ProviderChatController
{
    public function __construct(
        private ProviderRepository $providerRepository,
        private ProviderChatProxy $proxy,
    ) {
    }

    #[Route('/providers/{id}/chat/completions', name: 'admin_provider_chat', methods: ['POST'])]
    public function __invoke(string $id, Request $request): Response
    {
        $provider = $this->findProvider($id);

        try {
            $payload = json_decode($request->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->badRequest('Некорректный JSON в теле запроса');
        }

        if (!is_array($payload) || ($payload !== [] && array_is_list($payload))) {
            return $this->badRequest('Тело запроса должно быть JSON-объектом');
        }

        $model = $payload['model'] ?? null;
        if (!is_string($model) || trim($model) === '') {
            return $this->badRequest('Поле "model" обязательно и должно быть непустой строкой');
        }

        $messages = $payload['messages'] ?? null;
        if (!is_array($messages) || $messages === []) {
            return $this->badRequest('Поле "messages" обязательно и должно быть непустым массивом');
        }

        $stream = filter_var($payload['stream'] ?? false, \FILTER_VALIDATE_BOOL);

        return $this->proxy->handle($provider, $payload, trim($model), $stream);
    }

    private function findProvider(string $id): Provider
    {
        try {
            $uuid = Uuid::fromString($id);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Провайдер не найден');
        }

        $provider = $this->providerRepository->find($uuid);
        if ($provider === null) {
            throw new NotFoundHttpException('Провайдер не найден');
        }

        return $provider;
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
