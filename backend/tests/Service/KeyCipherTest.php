<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\ApiKey;
use App\Service\KeyCipher;
use PHPUnit\Framework\TestCase;

final class KeyCipherTest extends TestCase
{
    public function testEncryptsAndDecryptsKey(): void
    {
        $cipher = new KeyCipher('test-secret');
        $apiKey = new ApiKey();

        $cipher->apply($apiKey, 'sk-super-secret-value');

        self::assertSame('sk-super-secret-value', $cipher->decrypt($apiKey->getEncryptedKey()));
        self::assertSame('sk-super-secret-value', $cipher->decryptKey($apiKey));
        self::assertSame(hash('sha256', 'sk-super-secret-value'), $apiKey->getKeyHash());
        self::assertSame('sk-s...alue', $apiKey->getKeyPreview());
    }

    public function testCiphertextDiffersForSameInput(): void
    {
        $cipher = new KeyCipher('test-secret');

        self::assertNotSame($cipher->encrypt('secret'), $cipher->encrypt('secret'));
    }

    public function testCannotDecryptWithAnotherSecret(): void
    {
        $encrypted = (new KeyCipher('secret-one'))->encrypt('secret');

        $this->expectException(\RuntimeException::class);
        (new KeyCipher('secret-two'))->decrypt($encrypted);
    }

    public function testShortKeysAreFullyMasked(): void
    {
        $cipher = new KeyCipher('test-secret');

        self::assertSame('*******', $cipher->preview('short12'));
    }
}
