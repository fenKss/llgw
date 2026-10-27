<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ApiKey;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Шифрование ключей провайдеров.
 *
 * В БД не хранится ключ в открытом виде: только SHA-256 хеш и шифротекст.
 * Для обращения к провайдеру ключ расшифровывается в памяти процесса.
 */
class KeyCipher
{
    private string $secretKey;

    public function __construct(
        #[Autowire('%kernel.secret%')]
        string $appSecret,
    ) {
        $this->secretKey = sodium_crypto_generichash(
            'llgw-api-key|' . $appSecret,
            '',
            SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
        );
    }

    public function hash(string $plainKey): string
    {
        return hash('sha256', $plainKey);
    }

    public function encrypt(string $plainKey): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = sodium_crypto_secretbox($plainKey, $nonce, $this->secretKey);

        return base64_encode($nonce . $ciphertext);
    }

    public function decrypt(string $encrypted): string
    {
        $decoded = base64_decode($encrypted, true);
        if ($decoded === false || strlen($decoded) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new \RuntimeException('Некорректный шифротекст API-ключа');
        }

        $nonce = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($ciphertext, $nonce, $this->secretKey);

        if ($plain === false) {
            throw new \RuntimeException('Не удалось расшифровать API-ключ (изменился APP_SECRET?)');
        }

        return $plain;
    }

    public function decryptKey(ApiKey $apiKey): string
    {
        return $this->decrypt($apiKey->getEncryptedKey());
    }

    public function preview(string $plainKey): string
    {
        $length = strlen($plainKey);
        if ($length <= 8) {
            return str_repeat('*', max(4, $length));
        }

        return substr($plainKey, 0, 4) . '...' . substr($plainKey, -4);
    }

    public function apply(ApiKey $apiKey, string $plainKey): void
    {
        $apiKey
            ->setKeyHash($this->hash($plainKey))
            ->setEncryptedKey($this->encrypt($plainKey))
            ->setKeyPreview($this->preview($plainKey));
    }
}
