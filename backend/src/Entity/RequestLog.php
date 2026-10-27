<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Лог одного обращения к провайдеру (chat/completions или служебный /models).
 *
 * Фиксируется всегда: провайдер, ключ (маска), модель, HTTP-статус и длительность.
 * Тело ответа сохраняется только для неуспешных ответов — чтобы можно было
 * разобраться в причине падения, не раздувая БД успешными payload'ами.
 */
#[ORM\Entity(repositoryClass: \App\Repository\RequestLogRepository::class)]
#[ORM\Table(name: 'request_log')]
#[ORM\Index(name: 'idx_request_log_provider_created', columns: ['provider_id', 'created_at'])]
class RequestLog
{
    public const ACTION_CHAT = 'chat.completions';
    public const ACTION_MODELS = 'models.list';

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Provider::class)]
    #[ORM\JoinColumn(name: 'provider_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Provider $provider = null;

    #[ORM\ManyToOne(targetEntity: ApiKey::class)]
    #[ORM\JoinColumn(name: 'api_key_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?ApiKey $apiKey = null;

    /** Маска ключа на момент запроса: остаётся в логе даже после удаления ключа. */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $keyPreview = null;

    #[ORM\Column(length: 32)]
    private string $action = self::ACTION_CHAT;

    /** Имя модели, с которым реально ушли к провайдеру. */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $modelName = null;

    /** null — запрос не дошёл до ответа (транспортная ошибка/таймаут). */
    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $statusCode = null;

    #[ORM\Column(type: Types::INTEGER)]
    private int $durationMs = 0;

    #[ORM\Column]
    private bool $isStream = false;

    /** Текст транспортной ошибки, если HTTP-ответа не было. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $error = null;

    /** Тело ответа (обрезается), только для не-2xx. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $responseBody = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->id = Uuid::v4();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getProvider(): ?Provider
    {
        return $this->provider;
    }

    public function setProvider(?Provider $provider): self
    {
        $this->provider = $provider;

        return $this;
    }

    public function getApiKey(): ?ApiKey
    {
        return $this->apiKey;
    }

    public function setApiKey(?ApiKey $apiKey): self
    {
        $this->apiKey = $apiKey;

        return $this;
    }

    public function getKeyPreview(): ?string
    {
        return $this->keyPreview;
    }

    public function setKeyPreview(?string $keyPreview): self
    {
        $this->keyPreview = $keyPreview;

        return $this;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function setAction(string $action): self
    {
        $this->action = $action;

        return $this;
    }

    public function getModelName(): ?string
    {
        return $this->modelName;
    }

    public function setModelName(?string $modelName): self
    {
        $this->modelName = $modelName;

        return $this;
    }

    public function getStatusCode(): ?int
    {
        return $this->statusCode;
    }

    public function setStatusCode(?int $statusCode): self
    {
        $this->statusCode = $statusCode;

        return $this;
    }

    public function getDurationMs(): int
    {
        return $this->durationMs;
    }

    public function setDurationMs(int $durationMs): self
    {
        $this->durationMs = max(0, $durationMs);

        return $this;
    }

    public function isStream(): bool
    {
        return $this->isStream;
    }

    public function setIsStream(bool $isStream): self
    {
        $this->isStream = $isStream;

        return $this;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function setError(?string $error): self
    {
        $this->error = $error;

        return $this;
    }

    public function getResponseBody(): ?string
    {
        return $this->responseBody;
    }

    public function setResponseBody(?string $responseBody): self
    {
        $this->responseBody = $responseBody;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isFailure(): bool
    {
        return $this->statusCode === null
            || $this->statusCode < 200
            || $this->statusCode >= 300;
    }
}
