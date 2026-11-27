<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: \App\Repository\ProviderRepository::class)]
#[ORM\Table(name: 'provider')]
class Provider
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank(message: 'Название провайдера обязательно')]
    #[Assert\Length(max: 100, maxMessage: 'Название не может быть длиннее 100 символов')]
    private string $name = '';

    #[ORM\Column(length: 500)]
    #[Assert\NotBlank(message: 'URL провайдера обязателен')]
    #[Assert\Url(message: 'Некорректный URL', requireTld: false)]
    #[Assert\Length(max: 500)]
    private string $baseUrl = '';

    #[ORM\Column(type: Types::INTEGER)]
    #[Assert\PositiveOrZero(message: 'Приоритет не может быть отрицательным')]
    private int $priority = 100;

    #[ORM\Column]
    private bool $isActive = true;

    /**
     * До какого времени провайдер пропускается роутером. Выставляется
     * автоматически, если провайдер вернул 502 (шлюз недоступен): час
     * запросы к нему не отправляются, трафик идёт следующим кандидатам.
     * null — провайдер доступен (при учёте is_active).
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $unavailableUntil = null;

    /**
     * Как выключать reasoning у этого провайдера:
     * null — не трогать payload, openai | openrouter | qwen | glm — пресет,
     * custom — произвольные параметры из $reasoningParams.
     */
    #[ORM\Column(length: 32, nullable: true)]
    #[Assert\Choice(
        choices: ['openai', 'openrouter', 'qwen', 'glm', 'custom'],
        message: 'Неизвестный вариант отключения reasoning',
    )]
    private ?string $reasoningMode = null;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $reasoningParams = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** @var Collection<int, ApiKey> */
    #[ORM\OneToMany(targetEntity: ApiKey::class, mappedBy: 'provider', cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $apiKeys;

    /** @var Collection<int, ModelConfig> */
    #[ORM\OneToMany(targetEntity: ModelConfig::class, mappedBy: 'provider', cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $modelConfigs;

    public function __construct()
    {
        $this->id = Uuid::v4();
        $this->createdAt = new \DateTimeImmutable();
        $this->apiKeys = new ArrayCollection();
        $this->modelConfigs = new ArrayCollection();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = trim($name);

        return $this;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public function setBaseUrl(string $baseUrl): self
    {
        $this->baseUrl = rtrim(trim($baseUrl), '/');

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

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): self
    {
        $this->isActive = $isActive;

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
     * Участвует ли провайдер в роутинге прямо сейчас. Истёкший кулдаун
     * автоматически «оживляет» его, без отдельной задачи очистки.
     */
    public function isAvailable(?\DateTimeImmutable $now = null): bool
    {
        $now ??= new \DateTimeImmutable();

        return $this->unavailableUntil === null || $this->unavailableUntil <= $now;
    }

    public function getReasoningMode(): ?string
    {
        return $this->reasoningMode;
    }

    public function setReasoningMode(?string $reasoningMode): self
    {
        $mode = $reasoningMode === null ? null : trim($reasoningMode);

        $this->reasoningMode = $mode === '' ? null : $mode;

        return $this;
    }

    /** @return array<string, mixed>|null */
    public function getReasoningParams(): ?array
    {
        return $this->reasoningParams;
    }

    /** @param array<string, mixed>|null $reasoningParams */
    public function setReasoningParams(?array $reasoningParams): self
    {
        $this->reasoningParams = $reasoningParams;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** @return Collection<int, ApiKey> */
    public function getApiKeys(): Collection
    {
        return $this->apiKeys;
    }

    public function addApiKey(ApiKey $apiKey): self
    {
        if (!$this->apiKeys->contains($apiKey)) {
            $this->apiKeys->add($apiKey);
            $apiKey->setProvider($this);
        }

        return $this;
    }

    public function removeApiKey(ApiKey $apiKey): self
    {
        $this->apiKeys->removeElement($apiKey);

        return $this;
    }

    /** @return Collection<int, ModelConfig> */
    public function getModelConfigs(): Collection
    {
        return $this->modelConfigs;
    }

    public function addModelConfig(ModelConfig $modelConfig): self
    {
        if (!$this->modelConfigs->contains($modelConfig)) {
            $this->modelConfigs->add($modelConfig);
            $modelConfig->setProvider($this);
        }

        return $this;
    }

    public function removeModelConfig(ModelConfig $modelConfig): self
    {
        $this->modelConfigs->removeElement($modelConfig);

        return $this;
    }

    public function hasModel(string $modelName): bool
    {
        foreach ($this->modelConfigs as $config) {
            if ($config->getModelName() === $modelName) {
                return true;
            }
        }

        return false;
    }
}
