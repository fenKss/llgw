<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ApiKey;
use App\Entity\Provider;
use App\Entity\RequestLog;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Пишет лог обращения к провайдеру.
 *
 * Правило хранения тела ответа: только для не-2xx и транспортных ошибок —
 * успешные ответы могут быть большими (и это лишний шум в БД).
 *
 * Сбой записи лога не должен ломать проксирование: исключение гасится и
 * уходит в обычный лог приложения.
 */
class RequestLogger
{
    private const BODY_LIMIT = 4000;
    private const ERROR_LIMIT = 2000;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param float       $startedAt microtime(true) перед отправкой запроса
     * @param string|null $error     текст транспортной ошибки (HTTP-ответа не было)
     */
    public function log(
        Provider $provider,
        ?ApiKey $apiKey,
        string $action,
        ?string $model,
        ?int $status,
        float $startedAt,
        bool $stream = false,
        ?string $error = null,
        ?string $body = null,
    ): void {
        $log = (new RequestLog())
            ->setProvider($provider)
            ->setApiKey($apiKey)
            ->setKeyPreview($apiKey?->getKeyPreview())
            ->setAction($action)
            ->setModelName($model !== null && $model !== '' ? mb_substr($model, 0, 100) : null)
            ->setStatusCode($status)
            ->setDurationMs((int) round((microtime(true) - $startedAt) * 1000))
            ->setIsStream($stream)
            ->setError($this->truncate($error, self::ERROR_LIMIT))
            ->setResponseBody($this->shouldStoreBody($status) ? $this->truncate($body, self::BODY_LIMIT) : null);

        try {
            $this->entityManager->persist($log);
            $this->entityManager->flush();
        } catch (\Throwable $exception) {
            $this->logger->error('Не удалось записать лог запроса к провайдеру', [
                'provider' => $provider->getName(),
                'action' => $action,
                'model' => $model,
                'status' => $status,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function shouldStoreBody(?int $status): bool
    {
        return $status !== null && ($status < 200 || $status >= 300);
    }

    private function truncate(?string $value, int $limit): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        return mb_strlen($value) > $limit
            ? mb_substr($value, 0, $limit) . '… (обрезано, всего ' . mb_strlen($value) . ' символов)'
            : $value;
    }
}
