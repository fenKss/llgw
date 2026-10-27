<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Ошибки валидации сущностей/DTO — рендерятся в 422 JSON.
 */
class ValidationException extends \RuntimeException
{
    /**
     * @param array<string, string> $errors
     */
    public function __construct(
        private readonly array $errors,
        string $message = 'Ошибка валидации',
    ) {
        parent::__construct($message);
    }

    /** @return array<string, string> */
    public function getErrors(): array
    {
        return $this->errors;
    }
}
