<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\ApiKey;
use App\Entity\Provider;
use App\Service\KeyCipher;
use App\Service\ProviderChatProxy;
use App\Service\UpstreamClient;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Playground для ещё не добавленного провайдера.
 *
 * Клиент присылает base_url и ключ прямо в запросе: провайдер и ключ
 * создаются только в памяти и в БД не попадают. Это позволяет подтянуть
 * список моделей и пообщаться с ними, а затем — если модель понравилась —
 * зарегистрировать провайдера обычным POST /admin/providers и привязать ключ.
 */
#[Route('/admin/custom')]
class CustomProviderController
{
    public function __construct(
        private UpstreamClient $upstream,
        private KeyCipher $keyCipher,
        private ProviderChatProxy $proxy,
    ) {
    }

    #[Route('/models', name: 'admin_custom_models', methods: ['POST'])]
    public function models(Request $request): JsonResponse
    {
        [$provider, $apiKey] = $this->context($this->jsonBody($request));

        try {
            // log=false: в БД ещё нет ни провайдера, ни ключа.
            $models = $this->upstream->fetchModels($provider, $apiKey, false);
        } catch (TransportExceptionInterface $exception) {
            return $this->error(sprintf(
                'Не удалось подключиться к провайдеру: %s',
                $exception->getMessage(),
            ));
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage());
        }

        return new JsonResponse([
            'data' => $models,
            'total' => count($models),
        ]);
    }

    #[Route('/chat/completions', name: 'admin_custom_chat', methods: ['POST'])]
    public function chat(Request $request): Response
    {
        $payload = $this->jsonBody($request);
        [$provider, $apiKey] = $this->context($payload);

        $model = $payload['model'] ?? null;
        if (!is_string($model) || trim($model) === '') {
            throw new BadRequestHttpException('Поле "model" обязательно и должно быть непустой строкой');
        }

        $messages = $payload['messages'] ?? null;
        if (!is_array($messages) || $messages === []) {
            throw new BadRequestHttpException('Поле "messages" обязательно и должно быть непустым массивом');
        }

        $stream = filter_var($payload['stream'] ?? false, \FILTER_VALIDATE_BOOL);

        // Убираем служебные поля, которые не должны уйти к провайдеру
        $cleanPayload = $payload;
        unset($cleanPayload['base_url'], $cleanPayload['key']);

        // persist=false: не пишем request_log и не сохраняем состояние ключа.
        return $this->proxy->handle($provider, $cleanPayload, trim($model), $stream, false);
    }

    /**
     * Создаёт транзиентные (не привязанные к UnitOfWork) Provider и ApiKey.
     *
     * @param array<string, mixed> $payload
     *
     * @return array{Provider, ApiKey}
     */
    private function context(array $payload): array
    {
        $baseUrl = trim((string) ($payload['base_url'] ?? ''));
        if ($baseUrl === '') {
            throw new BadRequestHttpException('Поле "base_url" обязательно');
        }
        if (preg_match('~^https?://~i', $baseUrl) !== 1) {
            throw new BadRequestHttpException('Base URL должен начинаться с http:// или https://');
        }

        $plainKey = trim((string) ($payload['key'] ?? ''));
        if ($plainKey === '') {
            throw new BadRequestHttpException('Поле "key" обязательно: передайте API-ключ провайдера');
        }

        $provider = (new Provider())
            ->setName('Custom')
            ->setBaseUrl($baseUrl)
            ->setPriority(100);

        $apiKey = (new ApiKey())->setProvider($provider);
        $this->keyCipher->apply($apiKey, $plainKey);
        $provider->addApiKey($apiKey);

        return [$provider, $apiKey];
    }

    /** @return array<string, mixed> */
    private function jsonBody(Request $request): array
    {
        $content = trim($request->getContent());
        if ($content === '') {
            throw new BadRequestHttpException('Тело запроса не может быть пустым');
        }

        try {
            $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException('Некорректный JSON в теле запроса');
        }

        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new BadRequestHttpException('Тело запроса должно быть JSON-объектом');
        }

        return $data;
    }

    private function error(string $message): JsonResponse
    {
        return new JsonResponse([
            'error' => [
                'message' => $message,
                'type' => 'upstream_error',
                'code' => 'upstream_models_error',
            ],
        ], Response::HTTP_BAD_GATEWAY);
    }
}
