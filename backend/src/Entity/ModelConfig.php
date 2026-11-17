<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: \App\Repository\ModelConfigRepository::class)]
#[ORM\Table(name: 'model_config')]
#[ORM\UniqueConstraint(name: 'uniq_model_config_provider_model', columns: ['provider_id', 'model_name'])]
class ModelConfig
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Provider::class, inversedBy: 'modelConfigs')]
    #[ORM\JoinColumn(name: 'provider_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Provider $provider = null;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank(message: 'Название модели обязательно')]
    #[Assert\Length(max: 100, maxMessage: 'Название модели не может быть длиннее 100 символов')]
    private string $modelName = '';

    #[ORM\Column(type: Types::INTEGER)]
    #[Assert\PositiveOrZero(message: 'Приоритет модели не может быть отрицательным')]
    private int $priority = 100;

    #[ORM\Column]
    private bool $supportsStreaming = false;

    /**
     * Сколько запросов подряд упало по вине провайдера (5xx, upstream_rejected
     * и т.п.). На успешном ответе сбрасывается в 0.
     */
    #[ORM\Column(type: Types::INTEGER)]
    private int $consecutiveFailures = 0;

    /**
     * До какого времени модель пропускается роутером (кулдаун после серии
     * ошибок провайдера). null — модель доступна.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $unavailableUntil = null;

    public function __construct()
    {
        $this->id = Uuid::v4();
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

    public function getModelName(): string
    {
        return $this->modelName;
    }

    public function setModelName(string $modelName): self
    {
        $this->modelName = trim($modelName);

        return $this;
    }

    public function getPriority(): int
    {
        return $this->priority;
    }

    public function setPriority(int $priority): self
    {
        $this->priority = max(0, $priority);

        return $this;
    }

    public function isSupportsStreaming(): bool
    {
        return $this->supportsStreaming;
    }

    public function supportsStreaming(): bool
    {
        return $this->supportsStreaming;
    }

    public function setSupportsStreaming(bool $supportsStreaming): self
    {
        $this->supportsStreaming = $supportsStreaming;

        return $this;
    }

    public function getConsecutiveFailures(): int
    {
        return $this->consecutiveFailures;
    }

    public function setConsecutiveFailures(int $consecutiveFailures): self
    {
        $this->consecutiveFailures = max(0, $consecutiveFailures);

        return $this;
    }

    public function getUnavailableUntil(): ?\DateTimeImmutable
    {
        return $this->unavailableUntil;
    }

    public function setUnavailableUntil(?\DateTimeImmutable $unavailableUntil): self
    {
        $this->unavailableUntil = $unavailableUntil;

        return $this;
    }

    /**
     * Участвует ли модель в роутинге прямо сейчас. Истёкший кулдаун
     * автоматически «оживляет» её.
     */
    public function isAvailable(?\DateTimeImmutable $now = null): bool
    {
        $now ??= new \DateTimeImmutable();

        return $this->unavailableUntil === null || $this->unavailableUntil <= $now;
    }
}
