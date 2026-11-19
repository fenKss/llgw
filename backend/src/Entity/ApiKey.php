<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Ключ провайдера.
 *
 * Сам ключ в открытом виде в БД не хранится: сохраняются SHA-256 хеш (для поиска
 * и отображения) и шифротекст (нужен прокси, чтобы авторизоваться у провайдера).
 * Шифрование — KeyCipher (sodium secretbox, ключ выводится из APP_SECRET).
 */
#[ORM\Entity(repositoryClass: \App\Repository\ApiKeyRepository::class)]
#[ORM\Table(name: 'api_key')]
#[ORM\Index(columns: ['provider_id', 'last_used_at'], name: 'idx_api_key_provider_used')]
class ApiKey
{
    public const REMAINING_UNKNOWN = -1;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Provider::class, inversedBy: 'apiKeys')]
    #[ORM\JoinColumn(name: 'provider_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Provider $provider = null;

    #[ORM\Column(length: 64)]
    #[Assert\Length(exactly: 64)]
    private string $keyHash = '';

    #[ORM\Column(type: Types::TEXT)]
    private string $encryptedKey = '';

    /** Маскированное представление ключа для UI, например "sk-a...f3d9" */
    #[ORM\Column(length: 40)]
    private string $keyPreview = '';

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    /**
     * -1 — значение неизвестно (заголовки X-RateLimit-* ещё не приходили),
     * 0 — лимит исчерпан, >0 — сколько запросов осталось.
     */
    #[ORM\Column(type: Types::INTEGER)]
    #[Assert\GreaterThanOrEqual(value: -1, message: 'Оставшийся лимит задаётся в диапазоне от -1 (неизвестно) и выше')]
    private int $rateLimitRemaining = self::REMAINING_UNKNOWN;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $rateLimitReset = null;

    #[ORM\Column]
    private bool $isExhausted = false;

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

    public function getKeyHash(): string
    {
        return $this->keyHash;
    }

    public function setKeyHash(string $keyHash): self
    {
        $this->keyHash = $keyHash;

        return $this;
    }

    public function getEncryptedKey(): string
    {
        return $this->encryptedKey;
    }

    public function setEncryptedKey(string $encryptedKey): self
    {
        $this->encryptedKey = $encryptedKey;

        return $this;
    }

    public function getKeyPreview(): string
    {
        return $this->keyPreview;
    }

    public function setKeyPreview(string $keyPreview): self
    {
        $this->keyPreview = $keyPreview;

        return $this;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function setLastUsedAt(?\DateTimeImmutable $lastUsedAt): self
    {
        $this->lastUsedAt = $lastUsedAt;

        return $this;
    }

    public function getRateLimitRemaining(): int
    {
        return $this->rateLimitRemaining;
    }

    public function setRateLimitRemaining(int $rateLimitRemaining): self
    {
        $this->rateLimitRemaining = max(-1, $rateLimitRemaining);

        return $this;
    }

    public function getRateLimitReset(): ?\DateTimeImmutable
    {
        return $this->rateLimitReset;
    }

    public function setRateLimitReset(?\DateTimeImmutable $rateLimitReset): self
    {
        $this->rateLimitReset = $rateLimitReset;

        return $this;
    }

    public function isExhausted(): bool
    {
        return $this->isExhausted;
    }

    public function setIsExhausted(bool $isExhausted): self
    {
        $this->isExhausted = $isExhausted;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Обычно дата создания выставляется конструктором; сеттер нужен для
     * импорта и тестов (порядок ключей у провайдера определяется им).
     */
    public function setCreatedAt(\DateTimeImmutable $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    /**
     * Готов ли ключ к использованию прямо сейчас?
     * Ключ с истёкшим rate_limit_reset автоматически «оживает».
     */
    public function isAvailable(?\DateTimeImmutable $now = null): bool
    {
        $now ??= new \DateTimeImmutable();

        if ($this->rateLimitReset !== null && $this->rateLimitReset <= $now) {
            return true;
        }

        if ($this->isExhausted) {
            return false;
        }

        return $this->rateLimitRemaining !== 0;
    }

    /**
     * Снимает флаг «исчерпан», если окно сброса лимита уже прошло.
     *
     * Без этого ключ навсегда остаётся с is_exhausted = 1 и остатком 0:
     * маршрутизация его уже использует (isAvailable смотрит на reset), а UI
     * продолжает показывать «лимит исчерпан».
     *
     * @return bool было ли состояние устаревшим (нужно ли flush)
     */
    public function releaseExpiredLimit(?\DateTimeImmutable $now = null): bool
    {
        $now ??= new \DateTimeImmutable();

        $blocked = $this->isExhausted || $this->rateLimitRemaining === 0;
        if (!$blocked) {
            return false;
        }

        // Окно сброса ещё идёт — ключ действительно недоступен.
        if ($this->rateLimitReset !== null && $this->rateLimitReset > $now) {
            return false;
        }

        $this->isExhausted = false;
        $this->rateLimitRemaining = self::REMAINING_UNKNOWN;
        $this->rateLimitReset = null;

        return true;
    }

    public function touch(?\DateTimeImmutable $now = null): self
    {
        $this->lastUsedAt = $now ?? new \DateTimeImmutable();

        return $this;
    }
}
