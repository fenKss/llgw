<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ApiKey;
use App\Entity\ModelConfig;
use App\Entity\Provider;

/**
 * Кандидат на обслуживание запроса: провайдер + модель + упорядоченный список ключей.
 */
final class Candidate
{
    /**
     * @param ApiKey[] $keys ключи в порядке предпочтения (старейший первым; следующий берётся только при исчерпании предыдущего)
     */
    public function __construct(
        public readonly Provider $provider,
        public readonly ModelConfig $modelConfig,
        public readonly array $keys,
    ) {
    }

    public function modelName(): string
    {
        return $this->modelConfig->getModelName();
    }
}
